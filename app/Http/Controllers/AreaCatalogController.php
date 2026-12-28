<?php

namespace App\Http\Controllers;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\PriceChange;
use App\Models\PriceGroup;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\AreaCatalogService;
use App\Services\FrontendWorkspace;
use App\Support\BranchTree;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Level 2 (Unit) decides what each Level 3 (Area) sells and at what price.
 * The area prices live in product_prices under a price group named for the
 * area, so the existing warehouse/price-group pricing keeps working.
 */
class AreaCatalogController extends Controller
{
    public function update(Request $request, Branch $branch, AreaCatalogService $catalogs)
    {
        abort_unless(
            BranchTree::kindOf($branch) === 'area',
            422,
            'Only a Level 3 Area can receive products and prices.',
        );

        $data = $request->validate([
            'categories' => ['sometimes', 'array'],
            'categories.*' => ['string', 'max:120', 'distinct', 'exists:categories,code'],
            'items' => ['present', 'array'],
            'items.*.product_id' => ['required', 'uuid', 'distinct'],
            'items.*.price' => ['required', 'integer', 'min:1'],
        ]);

        $categories = array_values(array_unique(array_map('strval', $data['categories'] ?? [])));
        $items = collect($data['items'])->map(fn ($item) => [
            'product_id' => (string) $item['product_id'],
            'price' => (int) $item['price'],
        ])->values()->all();

        // Products use SoftDeletes, so trashed rows are left out just like
        // the old per-item `exists` rule did, in one query instead of N.
        $products = Product::whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        foreach ($items as $index => $item) {
            $product = $products->get($item['product_id']);
            if (! $product) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => "The selected items.{$index}.product id is invalid.",
                ]);
            }
            $category = (string) ($product->category ?: 'Other');
            if (! in_array($category, $categories, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => 'This product\'s category is not assigned to the area.',
                ]);
            }
        }

        $catalog = AreaCatalog::firstOrNew(['branch_id' => $branch->id]);
        $group = $catalog->price_group ?: $catalogs->nextGroupName($branch);
        $actor = $request->user()->username;
        $changes = [];

        DB::transaction(function () use ($catalog, $group, $categories, $items, $actor, &$changes) {
            $priceGroup = PriceGroup::firstOrCreate(['name' => $group]);

            $oldPrices = ProductPrice::where('price_group', $group)
                ->pluck('price', 'product_id')
                ->map(fn ($price) => (int) $price)
                ->all();
            $nextPrices = collect($items)->mapWithKeys(fn ($item) => [$item['product_id'] => $item['price']])->all();
            $nextIds = array_keys($nextPrices);

            $delete = ProductPrice::where('price_group', $group);
            if ($nextIds) {
                $delete->whereNotIn('product_id', $nextIds);
            }
            $delete->delete();

            $now = now();
            $rows = array_map(fn ($item) => [
                'product_id' => $item['product_id'],
                'price_group' => $group,
                'price' => $item['price'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $items);
            foreach (array_chunk($rows, 500) as $chunk) {
                ProductPrice::upsert($chunk, ['product_id', 'price_group'], ['price', 'updated_at']);
            }

            $changedIds = array_unique([...array_keys($oldPrices), ...$nextIds]);
            $changedProducts = $changedIds ? Product::whereIn('id', $changedIds)->get()->keyBy('id') : collect();
            $priceChanges = [];
            $changedProductIds = [];
            foreach ($changedIds as $productId) {
                $old = $oldPrices[$productId] ?? 0;
                $new = $nextPrices[$productId] ?? 0;
                $product = $changedProducts->get($productId);
                if ($old === $new || ! $product) {
                    continue;
                }
                $id = (string) Str::uuid();
                $priceChanges[] = [
                    'id' => $id,
                    'product_id' => $product->id,
                    'name' => mb_substr($product->name.' · '.$group, 0, 255),
                    'old_price' => $old,
                    'new_price' => $new,
                    'actor' => $actor,
                    'at' => $now->toDateTimeString(),
                ];
                $changedProductIds[] = (string) $product->id;
            }
            foreach (array_chunk($priceChanges, 500) as $chunk) {
                PriceChange::insert($chunk);
            }

            $catalog->fill([
                'price_group' => $group,
                'categories' => $categories,
                'items' => $items,
            ])->save();

            // Name the rows this save touched so other tabs fetch a delta
            // instead of rebuilding their whole workspace snapshot.
            $changes[] = ['collection' => FrontendWorkspace::key('areaCatalogs'), 'row_id' => (string) $catalog->id, 'op' => 'upsert'];
            if ($priceGroup->wasRecentlyCreated) {
                $changes[] = ['collection' => FrontendWorkspace::key('priceGroups'), 'row_id' => (string) $priceGroup->id, 'op' => 'upsert'];
            }
            foreach ($changedProductIds as $productId) {
                $changes[] = ['collection' => 'choronai-next-catalog-v1', 'row_id' => $productId, 'op' => 'upsert'];
            }
            foreach ($priceChanges as $change) {
                $changes[] = ['collection' => 'choronai-next-price-history-v1', 'row_id' => $change['id'], 'op' => 'upsert'];
            }
        });

        $request->attributes->set('workspace_changes', $changes);

        return response()->json($catalog->fresh());
    }
}
