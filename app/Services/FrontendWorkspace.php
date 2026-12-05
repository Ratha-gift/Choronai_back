<?php

namespace App\Services;

use App\Models;
use App\Support\Resources;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Presents relational API records in the existing frontend's collection shapes. */
class FrontendWorkspace
{
    public static function key(string $name): string
    {
        return 'choronai-'.$name.'-v1';
    }

    /**
     * $keys limits the snapshot to the collections named (the ones a commit
     * touched); null returns the whole workspace. A commit only processes the
     * keys it was sent, so the other collections cannot have changed.
     *
     * $ids limits those collections to the rows named, per key: a browser
     * that patched a few rows gets those back instead of the whole history.
     * Keys without an entry stay whole.
     */
    public function snapshot(Request $request, ?array $keys = null, array $ids = []): array
    {
        $only = $keys === null ? null : array_fill_keys($keys, true);
        $wanted = fn (string $key): bool => $only === null || isset($only[$key]);
        $idsFor = fn (string $key): ?array => array_key_exists($key, $ids) ? $ids[$key] : null;
        $data = [];
        $user = $request->user();
        $branches = Models\Branch::all()->keyBy('id');
        $warehouses = Models\Warehouse::all()->keyBy('id');
        $customers = Models\Customer::all()->keyBy('id');
        $groups = Models\UserGroup::all();
        // Branch-limited staff only read their own branch's documents. Master
        // data (products, customers, lookups) stays shared, so the POS can
        // still sell to any customer and another branch can send a transfer.
        $allowedWarehouses = $this->allowedWarehouseIds($user, $warehouses);
        foreach (Resources::all() as $path => [$model, , , , $view]) {
            $name = Str::camel(str_replace('-', '_', $path));
            $key = self::key($name);
            if (! $wanted($key)) {
                continue;
            }
            // The same view permission as the REST list: a page that is hidden
            // must not receive its data through the snapshot either.
            if (! $this->canView($user, $view)) {
                $data[$key] = [];

                continue;
            }
            $query = $model::query();
            if (($rowIds = $idsFor($key)) !== null) {
                $query->whereIn('id', $rowIds);
            }
            $data[$key] = $query->get()->map(function ($row) use ($path, $branches, $customers, $warehouses) {
                $out = $row->toArray();
                if ($path === 'warehouses') {
                    $out['branch'] = $branches->get($row->branch_id)?->name ?? $branches->first()?->name ?? '';
                }
                if ($path === 'branches') {
                    // One branch = one warehouse; the frontend keeps the link here.
                    $out['warehouse'] = $warehouses->firstWhere('branch_id', $row->id)?->name ?? '';
                }
                if ($path === 'member-cards') {
                    $out['customer'] = $customers->get($row->customer_id)?->phone ?? '';
                }

                return $out;
            })->all();
        }
        if ($wanted(self::key('userGroups'))) {
            $data[self::key('userGroups')] = $groups->map->toArray()->all();
        }
        // Deleted users stay in the table for old documents, but not in the list.
        if ($wanted(self::key('users'))) {
            $data[self::key('users')] = Models\User::where('username', 'not like', '%#deleted#%')
                ->when(! $user->hasPermission('users.view'), fn ($q) => $q->whereKey($user->id))
                ->when(($rowIds = $idsFor(self::key('users'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map->toApi()->all();
        }
        if ($wanted(self::key('permissions'))) {
            $data[self::key('permissions')] = $groups->mapWithKeys(fn ($group) => [$group->id => array_fill_keys($group->permissions ?? [], true)])->all();
        }
        if ($wanted('choronai-next-catalog-v1')) {
            $data['choronai-next-catalog-v1'] = $this->canView($user, ['products.view', 'sales.pos']) ? Models\Product::with('stockLevels', 'comboItems', 'suppliers', 'prices')
                ->when(($rowIds = $idsFor('choronai-next-catalog-v1')) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map(function ($product) use ($warehouses, $branches, $user) {
                $out = $product->toApi();
                $out['stock_by_location'] = [];
                foreach ($product->stockLevels as $level) {
                    $warehouse = $warehouses->get($level->warehouse_id);
                    $branch = $warehouse?->branch_id ?? $branches->first()?->id;
                    $out['stock_by_location'][json_encode([$branch, $level->warehouse_id])] = (float) $level->quantity;
                }
                if (! $user->hasPermission('products.cost')) {
                    unset($out['cost']);
                }

                return $out;
            })->all() : [];
        }
        if ($wanted('choronai-next-price-history-v1')) {
            $data['choronai-next-price-history-v1'] = $user->hasPermission('products.view') ? Models\PriceChange::query()
                ->when(($rowIds = $idsFor('choronai-next-price-history-v1')) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->toArray() : [];
        }
        foreach (['sales' => Models\Sale::class, 'saleReturns' => Models\SaleReturn::class,
            'stockReceives' => 'receive', 'stockIssues' => 'issue', 'adjustments' => 'adjustment'] as $name => $type) {
            $key = self::key($name);
            if (! $wanted($key)) {
                continue;
            }
            $stock = in_array($type, ['receive', 'issue', 'adjustment']);
            $query = $stock ? Models\StockDocument::where('kind', $type) : $type::query();
            if (($rowIds = $idsFor($key)) !== null) {
                $query->whereIn('id', $rowIds);
            }
            if ($stock && ! $user->hasPermission('stock.view')) {
                $data[$key] = [];

                continue;
            }
            if (! $stock && ! $user->hasPermission('sales.view')) {
                $query->where('created_by', $user->id);
            }
            if ($allowedWarehouses !== null) {
                if ($stock) {
                    // A transfer is sent by one branch and received by another:
                    // both sides must see it.
                    $query->where(fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouses)
                        ->orWhereIn('to_warehouse_id', $allowedWarehouses));
                } else {
                    $query->whereIn('warehouse_id', $allowedWarehouses);
                }
            }
            // Load every relation toApi() reads in one query each, not one per document.
            $with = $stock ? ['lines', 'warehouse', 'toWarehouse', 'creator'] : ['lines', 'warehouse', 'creator', 'customer', ...($type === Models\Sale::class ? ['payments', 'memberCard'] : [])];
            $documents = $query->with($with)->get();
            $saleReferences = $type === Models\SaleReturn::class
                ? Models\Sale::withTrashed()->whereIn('id', $documents->pluck('sale_id')->filter()->unique())->pluck('reference', 'id')
                : collect();
            $data[$key] = $documents->map(function ($document) use ($branches, $warehouses, $stock, $saleReferences) {
                $out = $document->toApi();
                if ($document instanceof Models\Sale) {
                    // The frontend's payment list (Sales → View / Add Payment).
                    $out['payments'] = $document->payments->map(fn ($payment) => [
                        'id' => (string) $payment->id, 'date' => $payment->paid_at, 'method' => $payment->method,
                        'amount' => $payment->amount, 'reference' => $document->reference,
                    ])->values()->all();
                }
                // The browser's "Attach Document" box reads `document`; returns carry none.
                if ($document instanceof Models\Sale || $stock) {
                    $out['document'] = $document->attachment;
                }
                $warehouse = $warehouses->get($document->warehouse_id);
                $out['branch'] = $branches->get($warehouse?->branch_id)?->name ?? $branches->first()?->name ?? '';
                if ($stock) {
                    $destination = $warehouses->get($document->to_warehouse_id);
                    $out['to_branch'] = $branches->get($destination?->branch_id)?->name ?? '';
                    $out['stock_applied'] = $document->workflow === 'legacy'
                        || ! in_array($document->status, ['pending', 'rejected'], true);
                    // The frontend calls a half-received transfer "partial".
                    if ($document->status === 'partially_received') {
                        $out['status'] = 'partial';
                    }
                    $out['to_warehouse'] = $destination?->name;
                }
                if ($document instanceof Models\SaleReturn) {
                    $out['reference_to'] = $saleReferences->get($document->sale_id);
                }

                return $out;
            })->all();
        }
        if ($wanted(self::key('registers'))) {
            $data[self::key('registers')] = Models\Register::with('user', 'warehouse')
                ->when(! $user->hasPermission('sales.registers') && ! $user->hasPermission('users.view'), fn ($q) => $q->where('user_id', $user->id))
                ->when($allowedWarehouses !== null, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouses))
                ->when(($rowIds = $idsFor(self::key('registers'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map->toApi()->all();
        }
        if ($wanted(self::key('suspendedSales'))) {
            $data[self::key('suspendedSales')] = Models\SuspendedSale::where('created_by', $user->id)
                ->when(($rowIds = $idsFor(self::key('suspendedSales'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map(fn ($row) => [
                    ...$row->toArray(), 'warehouse' => $warehouses->get($row->warehouse_id)?->name,
                    'customer' => $customers->get($row->customer_id)?->name, 'created_by' => $user->username,
                ])->all();
        }
        if ($wanted(self::key('rewardLedger'))) {
            $usernames = Models\User::pluck('username', 'id');
            $data[self::key('rewardLedger')] = ($user->hasPermission('memberCards.view') || $user->hasPermission('sales.pos'))
                ? Models\RewardEntry::query()
                    ->when($allowedWarehouses !== null, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouses))
                    ->when(($rowIds = $idsFor(self::key('rewardLedger'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                    ->get()->map(fn ($entry) => [
                        ...$entry->toArray(), 'event_id' => $entry->event_key, 'card_id' => $entry->member_card_id,
                        'date' => $entry->created_at, 'reference' => $entry->sale_id ?? $entry->reward_id,
                        'kind' => $entry->kind === 'reversal' ? 'return' : $entry->kind,
                        'created_by' => $usernames->get($entry->created_by),
                        ...($entry->details ?? []),
                    ])->all() : [];
        }
        foreach (['system', 'pos', 'mobile'] as $scope) {
            if ($wanted('choronai-'.$scope.'-settings-v1')) {
                $data['choronai-'.$scope.'-settings-v1'] = Settings::public($scope);
            }
        }
        if ($wanted('choronai-logo-v1')) {
            $data['choronai-logo-v1'] = Settings::get('system', 'logo', null);
        }

        return ['initialized' => true, 'backend' => 'laravel', 'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'), 'data' => $data];
    }

    /** True when the group has any of the list's view permissions (`settings.*` matches a module). */
    private function canView(Models\User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($user->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Warehouses a branch-limited staff member works with, or null when the
     * user sees every branch. Mirrors User::mayUseWarehouse(), but resolves the
     * whole list once instead of querying for every document.
     */
    private function allowedWarehouseIds(Models\User $user, Collection $warehouses): ?array
    {
        if ($user->hasPermission('branches.all')) {
            return null;
        }
        $branchIds = $user->groupBranchIds();
        if (! $branchIds) {
            $name = trim((string) $user->branch);
            if ($name === '') {
                return null;
            }
            $branchId = Models\Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
            $branchIds = $branchId ? [$branchId] : [];
        }

        return $warehouses->whereIn('branch_id', $branchIds)->keys()->values()->all();
    }
}
