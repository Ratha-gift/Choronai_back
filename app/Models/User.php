<?php

namespace App\Models;

use App\Support\BranchTree;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasUuids, Concerns\Audited;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token', 'legacy_password_hash'];

    protected $casts = ['password' => 'hashed'];

    protected $with = ['group'];

    protected static function booted(): void
    {
        // A phone that signed in as a disabled or removed staff member must
        // stop receiving shop broadcasts.
        $forget = function (self $user) {
            DeviceToken::where('owner_type', $user->getMorphClass())
                ->where('owner_id', $user->getKey())
                ->delete();
        };
        static::updated(function (self $user) use ($forget) {
            if ($user->wasChanged('status') && $user->status !== 'active') {
                $forget($user);
            }
        });
        static::deleted($forget);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class);
    }

    public function registers(): HasMany
    {
        return $this->hasMany(Register::class);
    }

    /** `settings.*` matches any permission inside that module. */
    public function hasPermission(string $permission): bool
    {
        if (str_ends_with($permission, '.*')) {
            return (bool) $this->group?->allowsModule(substr($permission, 0, -2));
        }

        return (bool) $this->group?->allows($permission);
    }

    /** Raw node ids ticked in Group Permissions → "Branch Access". */
    public function groupBranchTicks(): array
    {
        return collect($this->group?->permissions ?? [])
            ->filter(fn ($permission) => is_string($permission)
                && str_starts_with($permission, 'branches.')
                && $permission !== 'branches.all')
            ->map(fn ($permission) => substr($permission, strlen('branches.')))
            ->values()
            ->all();
    }

    /**
     * Selling branch ids ticked in Group Permissions → "Branch Access",
     * expanded through the company tree (a ticked area/unit grants every
     * branch below it). Empty = the group has no branch list (legacy rule).
     */
    public function groupBranchIds(): array
    {
        $ticks = $this->groupBranchTicks();

        return $ticks ? BranchTree::sellingBranchIds($ticks) : [];
    }

    /**
     * Staff with a branch and without "See all branches" (branches.all) work
     * only with the warehouses of their own branch. A group branch list
     * (Group Permissions → Branch Access) limits the warehouses further.
     */
    public function mayUseWarehouse(?string $warehouseId): bool
    {
        if (! $warehouseId || $this->hasPermission('branches.all')) {
            return true;
        }
        if ($this->groupBranchTicks()) {
            $ticks = $this->groupBranchIds();

            return in_array(
                Warehouse::whereKey($warehouseId)->value('branch_id'),
                $ticks,
                true,
            );
        }
        if ((string) $this->branch === '') {
            return true;
        }
        $name = trim((string) $this->branch);
        $branchId = Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
        if (! $branchId) {
            // A renamed or removed branch must not silently unlock every warehouse.
            return false;
        }
        $branchIds = BranchTree::sellingBranchIds([$branchId]);

        return in_array(
            Warehouse::whereKey($warehouseId)->value('branch_id'),
            $branchIds,
            true,
        );
    }

    /**
     * Warehouse ids this user works with, or null when every branch is allowed.
     * Mirrors mayUseWarehouse() in one query so lists can scope their rows.
     */
    public function allowedWarehouseIds(): ?array
    {
        if ($this->hasPermission('branches.all')) {
            return null;
        }
        $branchIds = [];
        if ($this->groupBranchTicks()) {
            $branchIds = $this->groupBranchIds();
        } else {
            $name = trim((string) $this->branch);
            if ($name === '') {
                return null;
            }
            $branchId = Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
            $branchIds = $branchId ? BranchTree::sellingBranchIds([$branchId]) : [];
        }

        return Warehouse::whereIn('branch_id', $branchIds)->pluck('id')
            ->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Selling branch ids this user is limited to, or null when every branch
     * is open (owner, "See all branches", or no branch at all).
     */
    public function branchScopeBranchIds(): ?array
    {
        if ($this->hasPermission('branches.all')) {
            return null;
        }
        if ($this->groupBranchTicks()) {
            return array_map('strval', $this->groupBranchIds());
        }
        $name = trim((string) $this->branch);
        if ($name === '') {
            return null;
        }
        $branchId = Branch::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->value('id');

        return $branchId ? array_map('strval', BranchTree::sellingBranchIds([$branchId])) : [];
    }

    /** Lowercase branch names inside this user's scope, or null for all branches. */
    public function branchScopeNames(): ?array
    {
        $ids = $this->branchScopeBranchIds();
        if ($ids === null) {
            return null;
        }

        return Branch::whereIn('id', $ids)->pluck('name')
            ->map(fn ($name) => mb_strtolower(trim((string) $name)))->all();
    }

    /** Whether a user account in $branch is inside this manager's branch scope. */
    public function mayAccessUserBranch(?string $branch): bool
    {
        $scope = $this->branchScopeNames();
        if ($scope === null) {
            return true;
        }

        return in_array(mb_strtolower(trim((string) $branch)), $scope, true);
    }

    public function isOwner(): bool
    {
        return (bool) $this->group?->is_owner;
    }

    /**
     * A user may only hand out rights they have themselves: the owner manages
     * every group; others only groups that are not the owner group and whose
     * permissions they all have. This stops "Admin makes itself Owner".
     */
    public function mayManageGroup(?UserGroup $group): bool
    {
        if ($this->isOwner()) {
            return true;
        }
        if (! $group || $group->is_owner) {
            return false;
        }

        return $this->mayGrant($group->permissions ?? []);
    }

    /** Every permission in $permissions is one this user has. */
    public function mayGrant(array $permissions): bool
    {
        return $this->isOwner()
            || collect($permissions)->every(fn ($permission) => $this->hasPermission((string) $permission)
                || (str_starts_with((string) $permission, 'branches.') && $this->hasPermission('branches.all')));
    }

    /** Editing, resetting the password of or deleting $user. */
    public function mayManageUser(User $user): bool
    {
        return $this->isOwner() || $user->id === $this->id || $this->mayManageGroup($user->group);
    }

    public function assertWarehouse(?string $warehouseId): void
    {
        abort_unless($this->mayUseWarehouse($warehouseId), 403, 'This warehouse belongs to another branch.');
    }

    /** Shape used by the frontend session and the Users page. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'name' => trim("{$this->first_name} {$this->last_name}"),
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'gender' => $this->gender,
            'branch' => $this->branch,
            'status' => $this->status,
            'group_id' => $this->group_id,
            'group' => $this->group?->description ?: $this->group?->name,
            'permissions' => $this->group?->is_owner ? ['*'] : ($this->group?->permissions ?? []),
        ];
    }
}
