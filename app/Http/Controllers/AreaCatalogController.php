<?php

namespace App\Http\Controllers;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\PriceChange;
use App\Models\PriceGroup;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Support\BranchTree;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Level 2 (Unit) decides what each Level 3 (Area) sells and at what price.
 * The area prices live in product_prices under a price group named for the
 * area, so the existing warehouse/price-group pricing keeps working.
 */
class AreaCatalogController extends Controller
{
    public function update(Request $request, Branch $branch)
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
            'items.*.product_id' => [
                'required', 'uuid', 'distinct',
                Rule::exists('products', 'id')->whereNull('deleted_at'),
            ],
            'items.*.price' => ['required', 'integer', 'min:1'],
        ]);

        $categories = array_values(array_unique(array_map('strval', $data['categories'] ?? [])));
        $items = collect($data['items'])->map(fn ($item) => [
            'product_id' => (string) $item['product_id'],
            'price' => (int) $item['price'],
        ])->values()->all();

        $products = Product::whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        foreach ($items as $index => $item) {
            $category = (string) ($products->get($item['product_id'])?->category ?: 'Other');
            if (! in_array($category, $categories, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => 'This product\'s category is not assigned to the area.',
                ]);
            }
        }

        $catalog = AreaCatalog::firstOrNew(['branch_id' => $branch->id]);
        $group = $catalog->price_group ?: $this->nextGroupName($branch);
        $actor = $request->user()->username;

        DB::transaction(function () use ($branch, $catalog, $group, $categories, $items, $actor) {
            if (! PriceGroup::where('name', $group)->exists()) {
                PriceGroup::create(['name' => $group]);
            }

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

            foreach ($items as $item) {
                ProductPrice::updateOrCreate(
                    ['product_id' => $item['product_id'], 'price_group' => $group],
                    ['price' => $item['price']],
                );
            }

            $changedIds = array_unique([...array_keys($oldPrices), ...$nextIds]);
            $changedProducts = Product::whereIn('id', $changedIds)->get()->keyBy('id');
            $at = now();
            foreach ($changedIds as $productId) {
                $old = $oldPrices[$productId] ?? 0;
                $new = $nextPrices[$productId] ?? 0;
                $product = $changedProducts->get($productId);
                if ($old === $new || ! $product) {
                    continue;
                }
                PriceChange::create([
                    'product_id' => $product->id,
                    'name' => mb_substr($product->name.' · '.$group, 0, 255),
                    'old_price' => $old,
                    'new_price' => $new,
                    'actor' => $actor,
                    'at' => $at,
                ]);
            }

            $catalog->fill([
                'price_group' => $group,
                'categories' => $categories,
                'items' => $items,
            ])->save();
        });

        return response()->json($catalog->fresh());
    }

    /** A collision-free price group name for an area, kept if the name changes later. */
    private function nextGroupName(Branch $area): string
    {
        $base = mb_substr('Area · '.($area->name ?: $area->name_km ?: 'Area'), 0, 120);
        $name = $base;
        $n = 2;
        while (PriceGroup::where('name', $name)->exists()) {
            $suffix = ' '.$n++;
            $name = mb_substr($base, 0, 120 - mb_strlen($suffix)).$suffix;
        }

        return $name;
    }
}
