<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Support\Audit;
use App\Support\Images;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Stock is never edited here: it only changes through stock documents and sales. */
class ProductController extends Controller
{
    public function index(Request $request)
    {
        $warehouseId = $request->query('warehouse_id');
        $priceGroup = $warehouseId ? Warehouse::whereKey($warehouseId)->value('price_group') : null;
        $query = Product::with('stockLevels', 'comboItems', 'suppliers', 'prices')
            ->when($request->query('category'), fn ($query, $category) => $query->where('category', $category));

        return CrudController::paginate($request, $query, ['name', 'sku', 'plu_code'], fn (Product $product) => $this->present($request, $product, $warehouseId, $priceGroup));
    }

    public function show(Request $request, Product $product)
    {
        $warehouseId = $request->query('warehouse_id');
        $priceGroup = $warehouseId ? Warehouse::whereKey($warehouseId)->value('price_group') : null;

        return $this->present($request, $product->load('stockLevels', 'comboItems', 'suppliers', 'prices'), $warehouseId, $priceGroup);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            // The browser's product id, so the frontend keeps pointing at it.
            'id' => ['sometimes', 'uuid', Rule::unique('products', 'id')],
            ...$this->rules(),
        ]);

        $product = DB::transaction(function () use ($data) {
            $product = Product::create([
                ...(isset($data['id']) ? ['id' => $data['id']] : []),
                ...$this->columns($data),
            ]);
            $this->saveChildren($product, $data);

            return $product;
        });

        return response()->json($product->load('stockLevels', 'comboItems', 'suppliers', 'prices')->toApi(), 201);
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate($this->rules($product->id));
        if (array_key_exists('cost', $data) && ! $request->user()->hasPermission('products.cost')) {
            unset($data['cost']);
        }
        // Changing the price needs "Product Price" (Group Permissions).
        if (array_key_exists('price', $data) && (int) $data['price'] !== (int) $product->price
            && ! $request->user()->hasPermission('products.price')) {
            abort(403, 'You do not have permission to change prices.');
        }
        $oldGroupPrices = $product->prices()->pluck('price', 'price_group')->map(fn ($price) => (int) $price)->all();
        if (array_key_exists('prices', $data) && ! $request->user()->hasPermission('products.price')) {
            $next = $this->groupPrices($data['prices']);
            ksort($oldGroupPrices);
            ksort($next);
            if ($oldGroupPrices !== $next) {
                abort(403, 'You do not have permission to change prices.');
            }
        }

        $oldImages = Images::pathsIn([$product->image, ...($product->gallery ?? [])]);
        DB::transaction(function () use ($request, $product, $data, $oldGroupPrices) {
            $oldPrice = $product->price;
            $product->update($this->columns($data));
            $this->saveChildren($product, $data);
            if (isset($data['price']) && (int) $data['price'] !== (int) $oldPrice) {
                $product->priceChanges()->create([
                    'name' => $product->name,
                    'old_price' => $oldPrice,
                    'new_price' => $data['price'],
                    'actor' => $request->user()->username,
                    'at' => now(),
                ]);
            }
            if (array_key_exists('prices', $data)) {
                $next = $this->groupPrices($data['prices']);
                foreach (array_keys($oldGroupPrices + $next) as $group) {
                    $old = $oldGroupPrices[$group] ?? 0;
                    $new = $next[$group] ?? 0;
                    if ($old === $new) {
                        continue;
                    }
                    $product->priceChanges()->create([
                        'name' => $product->name.' · '.$group,
                        'old_price' => $old,
                        'new_price' => $new,
                        'actor' => $request->user()->username,
                        'at' => now(),
                    ]);
                }
            }
        });
        // Photos taken off the product are removed from R2 (soft-deleted products keep theirs).
        $product->refresh();
        $kept = Images::pathsIn([$product->image, ...($product->gallery ?? [])]);
        foreach (array_diff($oldImages, $kept) as $path) {
            Images::delete($path);
        }

        return $product->load('stockLevels', 'comboItems', 'suppliers', 'prices')->toApi();
    }

    public function destroy(Product $product)
    {
        // Soft delete: old invoices and the stock ledger still point at it.
        $product->delete();

        return response()->noContent();
    }

    public function priceHistory(Product $product)
    {
        $rows = $product->priceChanges()->get();

        return ['rows' => $rows, 'total' => $rows->count()];
    }

    /** The stock ledger of one product, newest first. */
    public function movements(Request $request, Product $product)
    {
        $query = StockMovement::where('product_id', $product->id)
            ->when($request->query('warehouse_id'), fn ($query, $id) => $query->where('warehouse_id', $id));

        return CrudController::paginate($request, $query);
    }

    /** Remaining stock per expiry batch (product detail), earliest expiry first. */
    public function stockLots(Request $request, Product $product, StockService $stock)
    {
        $warehouseId = $request->query('warehouse_id');
        abort_if($warehouseId && ! Warehouse::whereKey($warehouseId)->exists(), 422, 'Unknown warehouse.');

        return ['lots' => $this->lotRows($product, $warehouseId, $stock)];
    }

    /** Fixes the expiry date of the stock left on one batch (a typing mistake). */
    public function correctStockLot(Request $request, Product $product, StockService $stock)
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'uuid', 'exists:warehouses,id'],
            'expiry' => ['present', 'nullable', 'date'],
            'new_expiry' => ['present', 'nullable', 'date'],
            'quantity' => ['nullable', 'numeric', 'min:0.001'],
        ]);
        $old = $data['expiry'] ? Carbon::parse($data['expiry'])->toDateString() : null;
        $new = $data['new_expiry'] ? Carbon::parse($data['new_expiry'])->toDateString() : null;
        abort_if($old === $new, 422, 'The new expiry date is the same as the old one.');

        $moved = DB::transaction(function () use ($data, $old, $new, $product, $stock) {
            $quantity = $stock->correctExpiry($product->id, $data['warehouse_id'], $old, $new, $data['quantity'] ?? null);
            abort_if($quantity <= 0, 422, 'That batch has no stock left.');
            Audit::log('update', 'stock_expiry', $product->id,
                ['expiry' => $old, 'quantity' => $quantity], ['expiry' => $new]);

            return $quantity;
        });

        // Every warehouse again: the browser filters by the user's branch.
        return ['moved' => $moved, 'lots' => $this->lotRows($product, null, $stock)];
    }

    private function lotRows(Product $product, ?string $warehouseId, StockService $stock): array
    {
        $today = now()->startOfDay();

        return array_map(function ($lot) use ($today) {
            $lot['days_left'] = $lot['expiry']
                ? (int) $today->diffInDays(Carbon::parse($lot['expiry'])->startOfDay(), false)
                : null;

            return $lot;
        }, $stock->lotsForProduct($product->id, $warehouseId));
    }

    /** Users without "products.cost" do not see the cost price. */
    private function present(Request $request, Product $product, ?string $warehouseId, ?string $priceGroup = null): array
    {
        $row = $product->toApi($warehouseId, $priceGroup);
        if (! $request->user()->hasPermission('products.cost')) {
            unset($row['cost']);
        }

        return $row;
    }

    /** Price group name => riel, from the API's list form. */
    private function groupPrices(array $prices): array
    {
        return collect($prices)
            ->mapWithKeys(fn ($row) => [(string) $row['group'] => (int) $row['price']])
            ->all();
    }

    private function rules(?string $id = null): array
    {
        $required = $id ? 'sometimes' : 'required';

        return [
            'sku' => [$required, 'string', 'max:60', Rule::unique('products')->ignore($id)],
            'plu_code' => ['nullable', 'string', 'max:10', 'regex:/^\d+$/', Rule::unique('products')->ignore($id)],
            'name' => [$required, 'string', 'max:200'],
            'type' => ['sometimes', 'in:standard,service,combo'],
            'category' => ['sometimes', 'string'],
            'sub_category' => ['nullable', 'string'],
            'brand' => ['nullable', 'string'],
            'unit' => ['sometimes', 'string'],
            'sale_unit' => ['nullable', 'string'],
            'purchase_unit' => ['nullable', 'string'],
            'price' => [$required, 'integer', 'min:0'],
            'cost' => ['sometimes', 'integer', 'min:0'],
            'additional' => ['sometimes', 'integer', 'min:0'],
            'alert_quantity' => ['sometimes', 'numeric', 'min:0'],
            'promotion' => ['nullable', 'array'],
            'promotion.price' => ['required_with:promotion', 'integer', 'min:0'],
            'promotion.start' => ['nullable', 'date'],
            'promotion.end' => ['nullable', 'date'],
            // Empty/null = the promotion applies to every price group.
            'promotion.group' => ['nullable', 'string', 'max:120', Rule::exists('price_groups', 'name')],
            'image' => ['nullable', 'string'],
            'gallery' => ['nullable', 'array'],
            'custom_fields' => ['nullable', 'array'],
            'details' => ['nullable', 'string'],
            'invoice_details' => ['nullable', 'string'],
            'combo_items' => ['sometimes', 'array'],
            'combo_items.*.product_id' => ['required', 'uuid', 'exists:products,id', Rule::notIn([$id])],
            'combo_items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'combo_items.*.price' => ['sometimes', 'integer', 'min:0'],
            'suppliers' => ['sometimes', 'array'],
            'suppliers.*.supplier' => ['required', 'string'],
            'suppliers.*.part_number' => ['nullable', 'string'],
            'suppliers.*.price' => ['sometimes', 'integer', 'min:0'],
            // One selling price per price group; a missing group uses `price`.
            'prices' => ['sometimes', 'array'],
            'prices.*.group' => ['required', 'string', 'max:120', 'distinct'],
            'prices.*.price' => ['required', 'integer', 'min:1'],
        ];
    }

    private function columns(array $data): array
    {
        $columns = collect($data)->except(['promotion', 'combo_items', 'suppliers', 'prices'])->all();
        // Empty text arrives as null; these columns are NOT NULL with a '' default.
        foreach (['sub_category', 'brand', 'sale_unit', 'purchase_unit', 'image', 'details', 'invoice_details'] as $text) {
            if (array_key_exists($text, $columns) && $columns[$text] === null) {
                $columns[$text] = '';
            }
        }
        if (array_key_exists('promotion', $data)) {
            $columns['promo_price'] = $data['promotion']['price'] ?? null;
            $columns['promo_start'] = $data['promotion']['start'] ?? null;
            $columns['promo_end'] = $data['promotion']['end'] ?? null;
            $columns['promo_price_group'] = ($data['promotion']['group'] ?? null) ?: null;
        }

        return $columns;
    }

    private function saveChildren(Product $product, array $data): void
    {
        if (array_key_exists('combo_items', $data)) {
            $product->comboItems()->delete();
            $product->comboItems()->createMany(array_map(fn ($item) => [
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'price' => $item['price'] ?? 0,
            ], $data['combo_items']));
        }
        if (array_key_exists('suppliers', $data)) {
            $product->suppliers()->delete();
            $product->suppliers()->createMany(array_map(fn ($item) => [
                'supplier' => $item['supplier'],
                'part_number' => $item['part_number'] ?? '',
                'price' => $item['price'] ?? 0,
            ], $data['suppliers']));
        }
        if (array_key_exists('prices', $data)) {
            $product->prices()->delete();
            $product->prices()->createMany(array_map(fn ($row) => [
                'price_group' => $row['group'],
                'price' => $row['price'],
            ], $data['prices']));
        }
    }
}
