<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\User;
use App\Support\AreaPricing;
use App\Support\Images;
use App\Support\Resources;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** List, create, update and delete for the simple lists in App\Support\Resources. */
class CrudController extends Controller
{
    public function index(Request $request, string $resource)
    {
        [$model, , $search, , $view] = Resources::find($resource);
        $this->authorizeView($request, $view);

        if ($resource === 'member-cards') {
            $query = $model::with('customer');
            $term = trim((string) $request->query('search', ''));
            if ($term !== '') {
                $digits = preg_replace('/[^0-9]/', '', $term);
                $query->where(function (Builder $where) use ($term, $digits) {
                    $where->whereRaw('LOWER(card_no) LIKE ?', ['%'.mb_strtolower($term).'%'])
                        ->orWhereHas('customer', function (Builder $customer) use ($term, $digits) {
                            $customer->where('phone', 'like', '%'.$term.'%');
                            if ($digits !== '') {
                                $customer->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?", ['%'.$digits.'%']);
                            }
                        });
                });
            }

            // Search is already applied across the card and its linked customer.
            $paging = clone $request;
            $paging->query->remove('search');

            return $this->paginate($paging, $query);
        }

        return $this->paginate($request, $model::query(), $search);
    }

    public function show(Request $request, string $resource, string $id)
    {
        [$model, , , , $view] = Resources::find($resource);
        $this->authorizeView($request, $view);

        return $model::findOrFail($id);
    }

    public function store(Request $request, string $resource)
    {
        [$model, $permission, , $rules] = Resources::find($resource);
        $this->authorizePermission($request, $permission, 'add');
        abort_if($resource === 'area-catalogs', 405, 'Area catalogs are saved through the catalog area endpoint.');
        $table = (new $model)->getTable();
        $data = $this->blankStrings($request->validate([
            // The browser's row id, so later edits from the frontend find the row.
            'id' => ['sometimes', 'uuid', Rule::unique($table, 'id')],
            ...$this->rules($rules, $model),
        ]), $rules);

        if ($model === Customer::class && empty($data['code'])) {
            $data['code'] = $this->nextCustomerCode();
        }
        if ($resource === 'categories' && array_key_exists('parent', $data)) {
            $this->assertCategoryParent((string) ($data['name'] ?? ''), (string) ($data['parent'] ?? ''));
        }
        $data = $this->storeInlineImage($resource, $data);

        return response()->json($model::create($data), 201);
    }

    public function update(Request $request, string $resource, string $id)
    {
        [$model, $permission, , $rules] = Resources::find($resource);
        $this->authorizePermission($request, $permission, 'edit');
        abort_if($resource === 'area-catalogs', 405, 'Area catalogs are saved through the catalog area endpoint.');
        $row = $model::findOrFail($id);
        $data = $this->blankStrings($request->validate($this->rules($rules, $model, $id, partial: true)), $rules);
        $data = $this->storeInlineImage($resource, $data);

        // A price group is referenced by name from products, warehouses,
        // customers and product prices. Renaming it would leave those rows
        // pointing at a group that no longer exists, so a group still in use
        // may not be renamed; the user creates a new one instead.
        if ($resource === 'price-groups' && isset($data['name']) && $data['name'] !== $row->name) {
            abort_if($this->priceGroupInUse($row->name), 409,
                'This price group is still used by products, warehouses, customers, prices or area catalogs, so it cannot be renamed. Create a new group instead.');
        }

        // A shop warehouse takes its selling prices from its Area catalog.
        if ($resource === 'warehouses' && array_key_exists('price_group', $data)) {
            $nextGroup = (string) ($data['price_group'] ?? '');
            if ($nextGroup !== (string) ($row->price_group ?? '') && AreaPricing::shopBranchForWarehouse($row)) {
                abort(409, 'A shop warehouse takes its price group from the Area catalog. Change it in Organization → Level 2 → Products & Prices.');
            }
        }

        // A category's parent is stored as the parent's name; a cycle would
        // detach it from the tree and hide it from the product form.
        if ($resource === 'categories' && array_key_exists('parent', $data)) {
            $this->assertCategoryParent((string) ($data['name'] ?? $row->name), (string) ($data['parent'] ?? ''), (string) $row->name);
        }

        if ($resource === 'branches' && isset($data['name']) && $data['name'] !== $row->name) {
            $oldName = (string) $row->name;
            $newName = (string) $data['name'];
            DB::transaction(function () use ($row, $data, $oldName, $newName) {
                $row->update($data); // logged by the Audited trait
                // Branch-limited users keep their branch by name, so a rename
                // must follow them or they lose every warehouse of the branch.
                User::whereRaw('LOWER(TRIM(branch)) = ?', [mb_strtolower(trim($oldName))])
                    ->update(['branch' => $newName]);
            });
        } elseif ($resource === 'categories' && isset($data['name']) && $data['name'] !== $row->name) {
            $oldName = (string) $row->name;
            $newName = (string) $data['name'];
            DB::transaction(function () use ($row, $data, $oldName, $newName) {
                $row->update($data);
                // Subcategories point at their parent by name.
                \App\Models\Category::where('parent', $oldName)->update(['parent' => $newName]);
            });
        } else {
            $row->update($data); // logged by the Audited trait
        }

        return $row;
    }

    public function destroy(Request $request, string $resource, string $id)
    {
        [$model, $permission] = Resources::find($resource);
        $this->authorizePermission($request, $permission, 'delete');
        abort_if($resource === 'area-catalogs', 405, 'Area catalogs are saved through the catalog area endpoint.');
        $row = $model::findOrFail($id);
        // Deleting a group still stored by name on other rows would leave them
        // pointing at a group that no longer exists, like renaming it would.
        if ($resource === 'price-groups') {
            abort_if($this->priceGroupInUse($row->name), 409,
                'This price group is still used by products, warehouses, customers, prices or area catalogs, so it cannot be deleted.');
        }
        if ($resource === 'branches') {
            abort_if(\App\Models\Branch::where('parent_id', $row->id)->exists(), 409,
                'This branch has child nodes (areas or shops). Move or delete them first.');
            abort_if(\App\Models\Warehouse::where('branch_id', $row->id)->exists(), 409,
                'This branch still owns a warehouse. Delete that warehouse first.');
            abort_if(User::where('username', 'not like', '%#deleted#%')
                ->whereRaw('LOWER(TRIM(branch)) = ?', [mb_strtolower(trim((string) $row->name))])->exists(), 409,
                'This branch is still assigned to users. Move those users to another branch first.');
        }
        if ($resource === 'categories') {
            abort_if(\App\Models\Category::where('parent', $row->name)->exists(), 409,
                'This category has subcategories. Move or delete them first.');
        }
        try {
            $row->delete();
        } catch (QueryException) {
            abort(409, 'This record is used by other records and cannot be deleted.');
        }

        return response()->noContent();
    }

    /** A category cannot be its own parent or sit under one of its subcategories. */
    private function assertCategoryParent(string $name, string $parent, ?string $originalName = null): void
    {
        $current = trim($parent);
        if ($current === '') {
            return;
        }
        $blocked = [mb_strtolower(trim($name))];
        if ($originalName !== null && trim($originalName) !== '') {
            $blocked[] = mb_strtolower(trim($originalName));
        }
        $seen = [];
        while ($current !== '') {
            $key = mb_strtolower($current);
            abort_if(in_array($key, $blocked, true), 422,
                'A category cannot be placed under itself or its own subcategory.');
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $row = \App\Models\Category::whereRaw('LOWER(name) = ?', [$key])->first();
            $current = $row ? trim((string) $row->parent) : '';
        }
    }

    /** Offline browser data URLs are stored as files instead of database text. */
    private function storeInlineImage(string $resource, array $data): array
    {
        if ($resource !== 'product-rewards' || ! isset($data['image']) || ! is_string($data['image'])
            || ! str_starts_with($data['image'], 'data:image/')) {
            return $data;
        }
        try {
            $path = Images::storeDataUrl($data['image'], 'products');
            if ($path) {
                $data['image'] = Images::browserUrl($path);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $data;
    }

    /** Every table that stores a price group by its name. */
    private function priceGroupInUse(string $name): bool
    {
        foreach ([
            ['product_prices', 'price_group'],
            ['warehouses', 'price_group'],
            ['customers', 'price_group'],
            ['products', 'promo_price_group'],
            ['area_catalogs', 'price_group'],
        ] as [$table, $column]) {
            if (DB::table($table)->where($column, $name)->exists()) {
                return true;
            }
        }
        foreach (DB::table('products')->whereNotNull('promotions')->pluck('promotions') as $raw) {
            $rows = is_string($raw) ? json_decode($raw, true) : $raw;
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row) && ($row['group'] ?? null) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /** "customers.edit" also accepts customers.add / customers.delete for those actions. */
    private function authorizePermission(Request $request, string $permission, string $action): void
    {
        $user = $request->user();
        $module = explode('.', $permission)[0];
        if (! $user->hasPermission($permission) && ! $user->hasPermission("{$module}.{$action}")) {
            abort(403, 'You do not have permission to do this.');
        }
    }

    /** Reading a list needs one of its view permissions (POS lists accept sales.pos). */
    private function authorizeView(Request $request, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($request->user()->hasPermission($permission)) {
                return;
            }
        }

        abort(403, 'You do not have permission to do this.');
    }

    /** Unique columns get a unique rule that ignores the row being edited. */
    /**
     * Empty text arrives as null (Laravel converts "" to null), but text
     * columns (string, email ...) are NOT NULL with a '' default: store ''.
     */
    private function blankStrings(array $data, array $rules): array
    {
        foreach ($data as $field => $value) {
            $rule = $rules[$field] ?? '';
            if ($value === null && ! preg_match('/date|uuid|numeric|integer|boolean|array|exists/', $rule)) {
                $data[$field] = '';
            }
        }

        return $data;
    }

    private function rules(array $rules, string $model, ?string $id = null, bool $partial = false): array
    {
        $table = (new $model)->getTable();
        $unique = ['code', 'name', 'card_no', 'description'];
        foreach ($rules as $field => $rule) {
            $parts = explode('|', $rule);
            if (in_array($field, $unique, true) && $this->isUnique($table, $field)) {
                $parts[] = Rule::unique($table, $field)->ignore($id);
            }
            if ($partial) {
                $parts = array_map(fn ($part) => $part === 'required' ? 'sometimes' : $part, $parts);
            }
            $rules[$field] = $parts;
        }

        return $rules;
    }

    private function isUnique(string $table, string $field): bool
    {
        static $unique = [
            'branches' => ['name'], 'warehouses' => ['code'], 'categories' => ['code'], 'units' => ['code'],
            'brands' => ['name'], 'customer_groups' => ['name'], 'price_groups' => ['name'], 'payment_terms' => ['description'],
            'currencies' => ['code'], 'tax_rates' => ['name'], 'product_rewards' => ['code'], 'customers' => ['code'], 'member_cards' => ['card_no'],
        ];

        return in_array($field, $unique[$table] ?? [], true);
    }

    private function nextCustomerCode(): string
    {
        $prefix = (string) Settings::get('system', 'customer_prefix', 'CUS');
        $last = Customer::where('code', 'like', "{$prefix}%")->orderByDesc('code')->value('code');
        $number = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix.str_pad($number, 4, '0', STR_PAD_LEFT);
    }

    /**
     * ?search=&sort=name&direction=asc&page=1&pageSize=50 → { rows, total }.
     * Without page, all rows are returned (what the frontend does today).
     */
    public static function paginate(Request $request, Builder $query, array $search = [], ?callable $map = null)
    {
        if ($term = $request->query('search')) {
            $query->where(function (Builder $where) use ($search, $term) {
                foreach ($search as $column) {
                    $where->orWhereRaw('LOWER(CAST('.$column.' AS TEXT)) LIKE ?', ['%'.mb_strtolower($term).'%']);
                }
            });
        }
        $sort = Str::snake((string) $request->query('sort'));
        $columns = $query->getModel()->getConnection()->getSchemaBuilder()->getColumnListing($query->getModel()->getTable());
        $query->orderBy(in_array($sort, $columns, true) ? $sort : 'created_at', $request->query('direction') === 'asc' ? 'asc' : 'desc');

        $total = (clone $query)->count();
        if ($page = (int) $request->query('page')) {
            $size = min(500, max(1, (int) $request->query('page_size', 50)));
            $query->forPage($page, $size);
        }
        $rows = $query->get();

        return ['rows' => $map ? $rows->map($map)->values() : $rows, 'total' => $total];
    }
}
