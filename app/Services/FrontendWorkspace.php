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
        // Small snapshots (a patched sale, settings) should not load every
        // master row the workspace might contain; each map loads on first use.
        $branches = null;
        $warehouses = null;
        $customers = null;
        $groups = null;
        $getBranches = function () use (&$branches) {
            return $branches ??= Models\Branch::all()->keyBy('id');
        };
        $getWarehouses = function () use (&$warehouses) {
            return $warehouses ??= Models\Warehouse::all()->keyBy('id');
        };
        $getCustomers = function () use (&$customers) {
            return $customers ??= Models\Customer::all()->keyBy('id');
        };
        $getGroups = function () use (&$groups) {
            return $groups ??= Models\UserGroup::all();
        };
        // Branch-limited staff only read their own branch's documents. Master
        // data (products, customers, lookups) stays shared, so the POS can
        // still sell to any customer and another branch can send a transfer.
        $allowedWarehouses = false;
        $allowed = function () use (&$allowedWarehouses, $getWarehouses, $user) {
            if ($allowedWarehouses === false) {
                $allowedWarehouses = $user->allowedWarehouseIds();
            }

            return $allowedWarehouses;
        };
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
            if (in_array($path, ['branches', 'warehouses'], true)) {
                $getBranches();
                $getWarehouses();
            } elseif ($path === 'member-cards') {
                $getCustomers();
            }
            $query = $model::query();
            if (($rowIds = $idsFor($key)) !== null) {
                $query->whereIn('id', $rowIds);
            }
            $data[$key] = $query->get()->map(function ($row) use ($path, $getBranches, $getCustomers, $getWarehouses) {
                $out = $row->toArray();
                if ($path === 'warehouses') {
                    $out['branch'] = $getBranches()->get($row->branch_id)?->name ?? $getBranches()->first()?->name ?? '';
                }
                if ($path === 'branches') {
                    // One shop branch = one warehouse; other tree nodes have none.
                    $out['warehouse'] = \App\Support\BranchTree::kindOf($row) === 'branch'
                        ? ($getWarehouses()->firstWhere('branch_id', $row->id)?->name ?? '')
                        : '';
                }
                if ($path === 'member-cards') {
                    $out['customer'] = $getCustomers()->get($row->customer_id)?->phone ?? '';
                }

                return $out;
            })->all();
        }
        if ($wanted(self::key('userGroups'))) {
            $data[self::key('userGroups')] = $getGroups()->map->toArray()->all();
        }
        // Deleted users stay in the table for old documents, but not in the list.
        if ($wanted(self::key('users'))) {
            $branchScope = $user->branchScopeNames();
            $users = Models\User::where('username', 'not like', '%#deleted#%');
            if (! $user->hasPermission('users.view')) {
                $users->whereKey($user->id);
            } elseif ($branchScope !== null) {
                // Branch-limited managers only receive the accounts of their
                // own branch scope (plus themselves, so the session stays valid).
                $users->where(function ($query) use ($branchScope, $user) {
                    $query->whereKey($user->id);
                    foreach ($branchScope as $name) {
                        $query->orWhereRaw('LOWER(TRIM(branch)) = ?', [$name]);
                    }
                });
            }
            if (($rowIds = $idsFor(self::key('users'))) !== null) {
                $users->whereIn('id', $rowIds);
            }
            $data[self::key('users')] = $users->get()->map->toApi()->all();
        }
        if ($wanted(self::key('permissions'))) {
            $data[self::key('permissions')] = $getGroups()->mapWithKeys(fn ($group) => [$group->id => array_fill_keys($group->permissions ?? [], true)])->all();
        }
        if ($wanted('choronai-next-catalog-v1')) {
            $canSeeCatalog = $this->canView($user, ['products.view', 'sales.pos', 'onlineOrders.*']);
            $stockScope = $canSeeCatalog ? $allowed() : [];
            $stockScopeLookup = $stockScope === null ? null : array_flip(array_map('strval', $stockScope));
            $data['choronai-next-catalog-v1'] = $canSeeCatalog ? Models\Product::with('stockLevels', 'comboItems', 'suppliers', 'prices')
                ->when(($rowIds = $idsFor('choronai-next-catalog-v1')) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map(function ($product) use ($getWarehouses, $getBranches, $user, $stockScope, $stockScopeLookup) {
                $out = $product->toApi(null, null, $stockScope);
                $out['stock_by_location'] = [];
                foreach ($product->stockLevels as $level) {
                    // Branch-limited staff only receive stock for their own
                    // warehouses instead of every branch's quantity.
                    if ($stockScopeLookup !== null && ! isset($stockScopeLookup[(string) $level->warehouse_id])) {
                        continue;
                    }
                    $warehouse = $getWarehouses()->get($level->warehouse_id);
                    $branch = $warehouse?->branch_id ?? $getBranches()->first()?->id;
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
            $warehouseScope = $allowed();
            if ($warehouseScope !== null) {
                if ($stock) {
                    // A transfer is sent by one branch and received by another:
                    // both sides must see it.
                    $query->where(fn ($q) => $q->whereIn('warehouse_id', $warehouseScope)
                        ->orWhereIn('to_warehouse_id', $warehouseScope));
                } else {
                    $query->whereIn('warehouse_id', $warehouseScope);
                }
            }
            // Sales are by far the largest collection (~20k rows); reading them
            // straight from the query builder avoids hydrating three Eloquent
            // models per sale and building them into arrays one row at a time.
            if ($type === Models\Sale::class && $rowIds === null) {
                $getBranches();
                $data[$key] = $this->salesSnapshot(
                    $user, $warehouseScope, $user->hasPermission('products.cost'),
                    $getBranches()->first()?->name ?? '',
                );

                continue;
            }
            // Load every relation toApi() reads in one query each, not one per document.
            $with = $stock ? ['lines', 'warehouse', 'toWarehouse', 'creator'] : ['lines', 'warehouse', 'creator', 'customer', ...($type === Models\Sale::class ? ['payments', 'memberCard'] : [])];
            $documents = $query->with($with)->get();
            $saleReferences = $type === Models\SaleReturn::class
                ? Models\Sale::withTrashed()->whereIn('id', $documents->pluck('sale_id')->filter()->unique())->pluck('reference', 'id')
                : collect();
            $paymentUsers = collect();
            if ($type === Models\Sale::class) {
                $paymentCreatorIds = $documents->flatMap(fn ($document) => $document->payments->pluck('created_by'))->filter()->unique();
                if ($paymentCreatorIds->isNotEmpty()) {
                    $paymentUsers = Models\User::whereIn('id', $paymentCreatorIds)->pluck('username', 'id');
                }
            }
            if ($documents->isEmpty()) {
                $data[$key] = [];

                continue;
            }
            $getBranches();
            $getWarehouses();
            $data[$key] = $documents->map(function ($document) use ($getBranches, $getWarehouses, $stock, $saleReferences, $paymentUsers) {
                $out = $document->toApi();
                if ($document instanceof Models\Sale) {
                    // The frontend's payment list (Sales → View / Add Payment).
                    $out['payments'] = $document->payments->map(fn ($payment) => [
                        'id' => (string) $payment->id, 'date' => $payment->paid_at, 'method' => $payment->method,
                        'amount' => $payment->amount, 'reference' => $document->reference,
                        'note' => $payment->note, 'created_by' => $paymentUsers->get($payment->created_by),
                    ])->values()->all();
                }
                // The browser's "Attach Document" box reads `document`.
                if ($document instanceof Models\Sale || $document instanceof Models\SaleReturn || $stock) {
                    $out['document'] = $document->attachment;
                }
                $warehouse = $getWarehouses()->get($document->warehouse_id);
                $out['branch'] = $getBranches()->get($warehouse?->branch_id)?->name ?? $getBranches()->first()?->name ?? '';
                if ($stock) {
                    $destination = $getWarehouses()->get($document->to_warehouse_id);
                    $out['to_branch'] = $getBranches()->get($destination?->branch_id)?->name ?? '';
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
            $warehouseScope = $allowed();
            $data[self::key('registers')] = Models\Register::with('user', 'warehouse')
                ->when(! $user->hasPermission('sales.registers') && ! $user->hasPermission('users.view'), fn ($q) => $q->where('user_id', $user->id))
                ->when($warehouseScope !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseScope))
                ->when(($rowIds = $idsFor(self::key('registers'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get()->map->toApi()->all();
        }
        if ($wanted(self::key('suspendedSales'))) {
            $rows = Models\SuspendedSale::where('created_by', $user->id)
                ->when(($rowIds = $idsFor(self::key('suspendedSales'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get();
            if ($rows->isNotEmpty()) {
                $getWarehouses();
                $getCustomers();
            }
            $data[self::key('suspendedSales')] = $rows->map(function ($row) use ($getWarehouses, $getCustomers, $user) {
                $base = $row->toArray();
                $productDiscounts = [];
                foreach ($row->items ?? [] as $item) {
                    $productId = is_array($item) ? ($item['product_id'] ?? $item['productId'] ?? null) : null;
                    if ($productId) {
                        $productDiscounts[(string) $productId] = $item['product_discount']
                            ?? $item['productDiscount']
                            ?? ['percent' => false, 'value' => 0];
                    }
                }

                return [
                    ...$base,
                    'date' => $base['created_at'] ?? null,
                    'product_discounts' => $productDiscounts,
                    'warehouse' => $getWarehouses()->get($row->warehouse_id)?->name,
                    'customer' => $getCustomers()->get($row->customer_id)?->name,
                    'created_by' => $user->username,
                ];
            })->all();
        }
        if ($wanted(self::key('rewardLedger'))) {
            $warehouseScope = $allowed();
            $allowedView = $user->hasPermission('memberCards.view') || $user->hasPermission('sales.pos');
            $entries = $allowedView ? Models\RewardEntry::query()
                ->when($warehouseScope !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseScope))
                ->when(($rowIds = $idsFor(self::key('rewardLedger'))) !== null, fn ($q) => $q->whereIn('id', $rowIds))
                ->get() : collect();
            $usernames = $entries->isNotEmpty() ? Models\User::whereIn('id', $entries->pluck('created_by')->filter()->unique())->pluck('username', 'id') : collect();
            $data[self::key('rewardLedger')] = $entries->map(fn ($entry) => [
                ...$entry->toArray(), 'event_id' => $entry->event_key, 'card_id' => $entry->member_card_id,
                'date' => $entry->created_at, 'reference' => $entry->sale_id ?? $entry->reward_id,
                'kind' => $entry->kind === 'reversal' ? 'return' : $entry->kind,
                'created_by' => $usernames->get($entry->created_by),
                ...($entry->details ?? []),
            ])->all();
        }
        // Mobile App settings are loaded and saved directly by their page:
        // their banners/albums are base64 images, which would otherwise make
        // every workspace download megabytes for a screen few users open.
        foreach (['system', 'pos', 'scale'] as $scope) {
            if ($wanted('choronai-'.$scope.'-settings-v1')) {
                $values = Settings::public($scope);
                if ($scope === 'scale') {
                    $values['scale_enabled'] = Settings::scaleEnabled($values) ? 'enable' : 'disable';
                }
                $data['choronai-'.$scope.'-settings-v1'] = $values;
            }
        }
        if ($wanted('choronai-logo-v1')) {
            $data['choronai-logo-v1'] = Settings::get('system', 'logo', null);
        }

        return ['initialized' => true, 'backend' => 'laravel', 'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'), 'data' => $data];
    }

    /**
     * Whether this reader is limited to a branch's warehouses. A scoped
     * reader's rows can disappear when a branch tree or warehouse link
     * changes, even though no document row itself was edited.
     */
    public function isBranchLimited(Models\User $user): bool
    {
        if ($user->hasPermission('branches.all')) {
            return false;
        }
        if ($user->groupBranchTicks()) {
            return true;
        }

        return trim((string) $user->branch) !== '';
    }

    /** Whether the collection is visible to this reader at all (permission level). */
    public function canSeeKey(Models\User $user, string $key): bool
    {
        foreach (Resources::all() as $path => [, , , , $view]) {
            $name = Str::camel(str_replace('-', '_', $path));
            if (self::key($name) === $key) {
                return $this->canView($user, $view);
            }
        }

        return match ($key) {
            'choronai-next-catalog-v1' => $this->canView($user, ['products.view', 'sales.pos', 'onlineOrders.*']),
            'choronai-next-price-history-v1' => $user->hasPermission('products.view'),
            'choronai-stockReceives-v1', 'choronai-stockIssues-v1', 'choronai-adjustments-v1' => $user->hasPermission('stock.view'),
            'choronai-rewardLedger-v1' => $this->canView($user, ['memberCards.view', 'sales.pos']),
            default => true,
        };
    }

    /**
     * Full sales collection without Eloquent hydration. Mirrors Sale::toApi()
     * and the sale-specific additions in snapshot() (payment list, document,
     * branch) field for field.
     */
    private function salesSnapshot(Models\User $user, ?array $warehouseScope, bool $includeCost, string $fallbackBranch): array
    {
        $canViewAll = $user->hasPermission('sales.view');
        $base = $this->saleQuery($canViewAll, $user, $warehouseScope)
            ->leftJoin('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->leftJoin('member_cards as mc', 'mc.id', '=', 's.member_card_id')
            ->select('s.*', 'w.name as __warehouse', 'b.name as __branch', 'c.name as __customer',
                'u.username as __creator', 'mc.card_no as __member_card')
            ->orderBy('s.id')
            ->cursor();

        $rows = [];
        $cards = [];
        $branches = [];
        foreach ($base as $sale) {
            $row = (array) $sale;
            $id = (string) $row['id'];
            $warehouse = $row['__warehouse'] ?? null;
            $branch = $row['__branch'] ?? $fallbackBranch;
            $customer = $row['__customer'] ?? null;
            $creator = $row['__creator'] ?? null;
            $card = $row['__member_card'] ?? null;
            unset($row['__warehouse'], $row['__branch'], $row['__customer'], $row['__creator'], $row['__member_card'], $row['deleted_at']);
            if (isset($row['date'])) {
                $row['date'] = $this->isoDate($row['date']);
            }
            if (isset($row['created_at'])) {
                $row['created_at'] = $this->isoDate($row['created_at']);
            }
            if (isset($row['updated_at'])) {
                $row['updated_at'] = $this->isoDate($row['updated_at']);
            }
            $row['needs_review'] = (bool) ($row['needs_review'] ?? false);
            $row['round_cash'] = (bool) ($row['round_cash'] ?? true);
            $row['created_by'] = $creator;
            $row['warehouse'] = $warehouse;
            $row['customer'] = $customer;
            $row['balance'] = max(0, $row['grand_total'] - $row['paid'] - $row['returned']);
            $rows[$id] = $row;
            $cards[$id] = $card;
            $branches[$id] = $branch;
        }

        $items = [];
        foreach ($this->saleQuery($canViewAll, $user, $warehouseScope)
            ->join('sale_lines as l', 'l.document_id', '=', 's.id')
            ->select('l.*')->orderBy('l.id')->cursor() as $line) {
            $item = (array) $line;
            $documentId = (string) $item['document_id'];
            unset($item['id'], $item['document_id']);
            if (isset($item['quantity'])) {
                $item['quantity'] = (float) $item['quantity'];
            }
            if (array_key_exists('expiries', $item) && is_string($item['expiries'])) {
                $item['expiries'] = json_decode($item['expiries'], true);
            }
            if (! $includeCost) {
                unset($item['cost']);
            }
            $items[$documentId][] = $item;
        }

        $payments = [];
        foreach ($this->saleQuery($canViewAll, $user, $warehouseScope)
            ->join('payments as p', 'p.sale_id', '=', 's.id')
            ->leftJoin('users as pu', 'pu.id', '=', 'p.created_by')
            ->select('p.id', 'p.sale_id', 'p.method', 'p.amount', 'p.paid_at', 'p.note',
                's.reference as __reference', 'pu.username as __creator')
            ->orderBy('p.id')->cursor() as $payment) {
            $documentId = (string) $payment->sale_id;
            if (! isset($rows[$documentId])) {
                continue;
            }
            $payments[$documentId][] = [
                'id' => (string) $payment->id,
                'date' => $this->isoDate($payment->paid_at),
                'method' => $payment->method,
                'amount' => $payment->amount,
                'reference' => $payment->__reference,
                'note' => $payment->note,
                'created_by' => $payment->__creator,
            ];
        }

        $out = [];
        foreach ($rows as $id => $row) {
            $row['items'] = $items[$id] ?? [];
            $row['member_card'] = $cards[$id];
            $row['payments'] = $payments[$id] ?? [];
            $row['document'] = $row['attachment'];
            $row['branch'] = $branches[$id];
            $out[] = $row;
        }

        return $out;
    }

    private function saleQuery(bool $canViewAll, Models\User $user, ?array $warehouseScope): \Illuminate\Database\Query\Builder
    {
        $months = (int) config('workspace.sales_months', 3);

        return DB::table('sales as s')
            ->whereNull('s.deleted_at')
            ->when($months > 0, fn ($query) => $query->where('s.date', '>=', now()->subMonthsNoOverflow($months)))
            ->when(! $canViewAll, fn ($query) => $query->where('s.created_by', $user->id))
            ->when($warehouseScope !== null, fn ($query) => $query->whereIn('s.warehouse_id', $warehouseScope));
    }

    private function isoDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.(\d+))?$/', $value, $match)) {
            $fraction = isset($match[3]) && $match[3] !== '' ? substr(str_pad($match[3], 6, '0'), 0, 6) : '000000';

            return $match[1].'T'.$match[2].'.'.$fraction.'Z';
        }

        return \Illuminate\Support\Carbon::parse($value)->toJSON();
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
}
