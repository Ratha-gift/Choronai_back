<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Models\Register;
use App\Models\UserGroup;
use App\Services\FrontendWorkspace;
use App\Support\Audit;
use App\Support\BranchTree;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['register_status' => ['nullable', 'in:open,closed,none']]);
        $query = User::query()->withExists([
            'registers as has_open_register' => fn ($query) => $query->where('status', 'open'),
            'registers as has_register',
        ]);
        $actor = $request->user();
        $branchScope = $actor?->branchScopeNames();
        if ($branchScope !== null) {
            // A branch-limited manager sees only accounts inside their scope.
            $query->where(function ($branchQuery) use ($branchScope, $actor) {
                $branchQuery->whereKey($actor->id);
                foreach ($branchScope as $name) {
                    $branchQuery->orWhereRaw('LOWER(TRIM(branch)) = ?', [$name]);
                }
            });
        }
        match ($request->query('register_status')) {
            'open' => $query->whereHas('registers', fn ($query) => $query->where('status', 'open')),
            'closed' => $query->whereHas('registers')->whereDoesntHave('registers', fn ($query) => $query->where('status', 'open')),
            'none' => $query->whereDoesntHave('registers'),
            default => null,
        };

        return CrudController::paginate($request, $query, ['username', 'first_name', 'last_name', 'email'], fn (User $user) => [
            ...$user->toApi(),
            'register_status' => $user->has_open_register ? 'open' : ($user->has_register ? 'closed' : 'none'),
            'has_open_register' => (bool) $user->has_open_register,
        ]);
    }

    public function registers(Request $request, User $user)
    {
        $this->ensureUserBranch($request, $user);

        return CrudController::paginate($request, Register::with('user', 'warehouse')->where('user_id', $user->id),
            ['status'], fn (Register $register) => $register->toApi());
    }

    public function show(Request $request, User $user)
    {
        $this->ensureUserBranch($request, $user);

        return $user->toApi();
    }

    public function store(Request $request)
    {
        $data = $this->blanks($request->validate($this->rules() + [
            // The browser's row id, so the frontend keeps pointing at this user.
            'id' => ['sometimes', 'uuid', Rule::unique('users', 'id')],
            // Optional: the browser sets the password through
            // PUT users/{user}/password so it never travels inside a synced
            // collection. Without one the account cannot sign in.
            'password' => 'nullable|string|min:6',
        ]));
        $this->assertMayAssign($request, $data['group_id']);
        $this->assertMayBranch($request, $data['group_id'], $data['branch'] ?? null);
        $user = User::create([...$data, 'password' => ($data['password'] ?? null) ?: Str::random(64)]);
        $request->attributes->set('workspace_changes', [
            ['collection' => FrontendWorkspace::key('users'), 'row_id' => (string) $user->id, 'op' => 'upsert'],
        ]);

        return response()->json($user->refresh()->toApi(), 201);
    }

    public function update(Request $request, User $user)
    {
        $data = $this->blanks($request->validate($this->rules($user->id) + ['password' => 'nullable|string|min:6']));
        if (empty($data['password'])) {
            unset($data['password']);
        }
        abort_unless($request->user()->mayManageUser($user), 403, 'Only the owner can change this account.');
        $this->ensureUserBranch($request, $user);
        if (isset($data['group_id']) && $data['group_id'] !== $user->group_id) {
            $this->assertMayAssign($request, $data['group_id']);
        }
        if (array_key_exists('group_id', $data) || array_key_exists('branch', $data)) {
            $this->assertMayBranch(
                $request,
                $data['group_id'] ?? $user->group_id,
                array_key_exists('branch', $data) ? $data['branch'] : $user->branch,
                $user,
            );
        }
        $this->keepAnOwner($user, $data);
        $user->update($data);
        if (($data['status'] ?? null) === 'inactive' || isset($data['password'])) {
            $user->tokens()->delete();
        }
        $request->attributes->set('workspace_changes', [
            ['collection' => FrontendWorkspace::key('users'), 'row_id' => (string) $user->id, 'op' => 'upsert'],
        ]);

        return $user->refresh()->toApi();
    }

    /**
     * Sets (or resets) an account's password. Separate from the Users row on
     * purpose: the row is part of the synced workspace collections, a password
     * never is. Also signs the account out of its open devices.
     */
    public function password(Request $request, User $user)
    {
        abort_unless($request->user()->mayManageUser($user), 403, 'Only the owner can change this account.');
        $this->ensureUserBranch($request, $user);
        $data = $request->validate(['password' => 'required|string|min:6']);

        $user->update(['password' => $data['password']]);
        $user->tokens()->delete();

        return response()->noContent();
    }

    public function destroy(Request $request, User $user)
    {
        abort_if($user->id === $request->user()->id, 422, 'You cannot delete your own account.');
        abort_unless($request->user()->mayManageUser($user), 403, 'Only the owner can delete this account.');
        $this->ensureUserBranch($request, $user);
        $this->keepAnOwner($user, ['status' => 'deleted']);
        $user->tokens()->delete();
        // Keep the row for old documents; the account can no longer sign in.
        $user->update(['status' => 'inactive', 'username' => $user->username.'#deleted#'.now()->timestamp]);
        Audit::log('delete', 'user', $user->id);

        return response()->noContent();
    }

    /** Empty text arrives as null; these columns are NOT NULL with a '' default. */
    private function blanks(array $data): array
    {
        foreach (['last_name', 'phone', 'gender', 'branch'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $data[$field] = '';
            }
        }

        return $data;
    }

    private function rules(?string $id = null): array
    {
        return [
            'first_name' => [$id ? 'sometimes' : 'required', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'username' => [$id ? 'sometimes' : 'required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.-]+$/', Rule::unique('users')->ignore($id)],
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', 'string'],
            'gender' => ['nullable', 'string'],
            'branch' => ['nullable', 'string'],
            'group_id' => [$id ? 'sometimes' : 'required', 'uuid', 'exists:user_groups,id'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** Nobody can put a user in a group with more rights than their own. */
    private function assertMayAssign(Request $request, string $groupId): void
    {
        abort_unless(
            $request->user()->mayManageGroup(UserGroup::find($groupId)),
            403,
            'You cannot give a user more rights than you have.',
        );
    }

    /** A branch-limited manager must not reach an account of another branch. */
    private function ensureUserBranch(Request $request, User $user): void
    {
        $actor = $request->user();
        if ($actor && (string) $actor->id === (string) $user->id) {
            return;
        }
        abort_unless($actor?->mayAccessUserBranch($user->branch), 403,
            'This account belongs to another branch.');
    }

    /**
     * Group Permissions → Branch Access ticks limit which branches the group's
     * users can be put in (expanded through the company tree; "See all
     * branches" ignores the list). A branch-limited manager can only put
     * users in branches inside their own scope.
     */
    private function assertMayBranch(Request $request, ?string $groupId, ?string $branch, ?User $target = null): void
    {
        $branch = trim((string) $branch);
        $group = UserGroup::find($groupId);
        $permissions = collect($group?->permissions ?? []);
        $actor = $request->user();
        $scope = $actor?->branchScopeBranchIds();
        $unchangedSelf = $target && $actor
            && (string) $target->id === (string) $actor->id
            && $branch === trim((string) $target->branch);
        if ($scope !== null && ! $unchangedSelf) {
            $branchId = $branch === '' ? null : Branch::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($branch)])->value('id');
            abort_unless(
                $branchId !== null && in_array((string) $branchId, array_map('strval', $scope), true),
                422,
                'You can only assign a branch inside your own branch access.',
            );
        }
        if ($permissions->contains('branches.all')) {
            return;
        }
        $ticks = $permissions
            ->filter(fn ($permission) => is_string($permission)
                && str_starts_with($permission, 'branches.')
                && $permission !== 'branches.all')
            ->map(fn ($permission) => substr($permission, strlen('branches.')))
            ->values()
            ->all();
        if (! $ticks || $branch === '') {
            return;
        }
        $branchId = Branch::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($branch)])->value('id');
        abort_unless(
            $branchId !== null && in_array((string) $branchId, array_map('strval', BranchTree::sellingBranchIds($ticks)), true),
            422,
            'This branch is not one this group may use.',
        );
    }

    /** The shop must always keep at least one active owner. */
    private function keepAnOwner(User $user, array $changes): void
    {
        if (! $user->group?->is_owner) {
            return;
        }
        $losesOwner = ($changes['status'] ?? 'active') !== 'active'
            || (isset($changes['group_id']) && ! UserGroup::find($changes['group_id'])?->is_owner);
        $others = User::where('id', '!=', $user->id)->where('status', 'active')
            ->whereHas('group', fn ($query) => $query->where('is_owner', true))->exists();
        abort_if($losesOwner && ! $others, 422, 'At least one active owner account is required.');
    }
}
