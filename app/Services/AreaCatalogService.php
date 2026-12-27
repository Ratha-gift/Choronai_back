<?php

namespace App\Services;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\PriceChange;
use App\Models\PriceGroup;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Support\BranchTree;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a product's Area Catalog membership in step with the Add/Edit Product
 * "Apply to Organization" selection. Existing area prices are never replaced:
 * a product already in an Area keeps its price and only new Areas receive the
 * product's base selling price.
 */
class AreaCatalogService
{
    /** A collision-free price group name for an area, kept if the name changes later. */
    public function nextGroupName(Branch $area): string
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

    /** Area (Level 3) branch ids whose catalog currently includes the product. */
    public function areaIdsForProduct(string $productId): array
    {
        $out = [];
        foreach (AreaCatalog::all() as $catalog) {
            foreach (is_array($catalog->items) ? $catalog->items : [] as $item) {
                $id = is_array($item) ? ($item['product_id'] ?? $item['productId'] ?? null) : null;
                if ($id !== null && (string) $id === $productId) {
                    $out[] = (string) $catalog->branch_id;
                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Sets the Area Catalog membership of one product to $areaIds and returns
     * the ids of catalogs that changed. Call inside a DB transaction.
     *
     * @param  string[]  $areaIds  Level 3 Area branch ids
     * @return string[]
     */
    public function apply(Product $product, array $areaIds, string $actor): array
    {
        $areaIds = array_values(array_unique(array_map('strval', $areaIds)));
        $areas = Branch::whereIn('id', $areaIds)->get()->keyBy('id');
        $catalogs = AreaCatalog::all()->keyBy(fn ($row) => (string) $row->branch_id);
        $category = (string) ($product->category ?: 'Other');
        $changed = [];
        $at = now();

        foreach ($areaIds as $areaId) {
            $area = $areas->get($areaId);
            if (! $area || BranchTree::kindOf($area) !== 'area') {
                continue;
            }
            $catalog = $catalogs->get($areaId);
            if (! $catalog) {
                $group = $this->nextGroupName($area);
                $catalog = new AreaCatalog([
                    'branch_id' => $areaId,
                    'price_group' => $group,
                    'categories' => [],
                    'items' => [],
                ]);
            } else {
                $group = (string) $catalog->price_group;
                if ($group === '') {
                    $group = $this->nextGroupName($area);
                    $catalog->price_group = $group;
                }
            }
            if (! PriceGroup::where('name', $group)->exists()) {
                PriceGroup::create(['name' => $group]);
            }

            $items = $this->normalizeItems($catalog->items ?? []);
            foreach ($items as $item) {
                if ($item['product_id'] === (string) $product->id) {
                    // Already in this area: keep its area price untouched.
                    if ($catalog->isDirty()) {
                        $catalog->save();
                        $changed[] = (string) $catalog->id;
                    }
                    continue 2;
                }
            }

            $price = (int) $product->price;
            if ($price < 1) {
                throw ValidationException::withMessages([
                    'applies_to' => 'Set a selling price of at least 1 before applying this product to an Area.',
                ]);
            }
            $categories = array_values(array_unique(array_map(
                'strval',
                is_array($catalog->categories) ? $catalog->categories : []
            )));
            if (! in_array($category, $categories, true)) {
                $categories[] = $category;
            }
            $items[] = ['product_id' => (string) $product->id, 'price' => $price];
            $catalog->fill([
                'price_group' => $group,
                'categories' => $categories,
                'items' => $items,
            ])->save();
            $changed[] = (string) $catalog->id;

            $old = (int) (ProductPrice::where('product_id', $product->id)
                ->where('price_group', $group)
                ->value('price') ?? 0);
            ProductPrice::updateOrCreate(
                ['product_id' => $product->id, 'price_group' => $group],
                ['price' => $price],
            );
            if ($old !== $price) {
                PriceChange::create([
                    'product_id' => $product->id,
                    'name' => mb_substr($product->name.' · '.$group, 0, 255),
                    'old_price' => $old,
                    'new_price' => $price,
                    'actor' => $actor,
                    'at' => $at,
                ]);
            }
        }

        foreach ($catalogs as $catalog) {
            if (in_array((string) $catalog->branch_id, $areaIds, true)) {
                continue;
            }
            $items = $this->normalizeItems($catalog->items ?? []);
            $kept = [];
            $removedPrice = null;
            foreach ($items as $item) {
                if ($item['product_id'] === (string) $product->id) {
                    $removedPrice = (int) $item['price'];
                    continue;
                }
                $kept[] = $item;
            }
            if ($removedPrice === null) {
                continue;
            }
            $group = (string) $catalog->price_group;
            $stored = $group !== ''
                ? ProductPrice::where('product_id', $product->id)->where('price_group', $group)->first()
                : null;
            $old = $stored ? (int) $stored->price : $removedPrice;
            if ($stored) {
                $stored->delete();
            }
            $catalog->fill(['items' => $kept])->save();
            $changed[] = (string) $catalog->id;
            if ($group !== '') {
                PriceChange::create([
                    'product_id' => $product->id,
                    'name' => mb_substr($product->name.' · '.$group, 0, 255),
                    'old_price' => $old,
                    'new_price' => 0,
                    'actor' => $actor,
                    'at' => $at,
                ]);
            }
        }

        return array_values(array_unique($changed));
    }

    /** @return array<int, array{product_id: string, price: int}> */
    private function normalizeItems(mixed $items): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = $item['product_id'] ?? $item['productId'] ?? null;
            if ($id === null || $id === '') {
                continue;
            }
            $out[] = ['product_id' => (string) $id, 'price' => (int) ($item['price'] ?? 0)];
        }

        return $out;
    }
}
