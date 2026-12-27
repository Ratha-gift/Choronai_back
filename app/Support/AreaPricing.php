<?php

namespace App\Support;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\Warehouse;

/**
 * Option A: a shop warehouse takes its selling prices from the Area catalog
 * above its shop branch. The manual warehouse price group stays only as the
 * fallback for warehouses with no Area catalog linked yet.
 */
class AreaPricing
{
    public static function priceGroupForWarehouse(Warehouse|string|null $warehouse): string
    {
        if (is_string($warehouse)) {
            $warehouse = $warehouse !== '' ? Warehouse::find($warehouse) : null;
        }
        if (! $warehouse) {
            return '';
        }

        $area = self::areaForWarehouse($warehouse);
        if ($area) {
            $group = (string) AreaCatalog::where('branch_id', $area->id)->value('price_group');
            if ($group !== '') {
                return $group;
            }
        }

        return (string) ($warehouse->price_group ?? '');
    }

    /** The Level 3 Area above a shop-linked warehouse, when there is one. */
    public static function areaForWarehouse(Warehouse $warehouse): ?Branch
    {
        $branch = self::shopBranchForWarehouse($warehouse);
        $parentId = $branch?->parent_id ?: null;
        if (! $parentId) {
            return null;
        }
        $area = Branch::find($parentId);

        return $area && BranchTree::kindOf($area) === 'area' ? $area : null;
    }

    public static function shopBranchForWarehouse(Warehouse $warehouse): ?Branch
    {
        $branchId = $warehouse->branch_id ?: null;
        if (! $branchId) {
            return null;
        }
        $branch = Branch::find($branchId);

        return $branch && BranchTree::kindOf($branch) === 'branch' ? $branch : null;
    }

    /** The Area catalog above a shop-linked warehouse, when one exists. */
    public static function catalogForWarehouse(Warehouse|string|null $warehouse): ?AreaCatalog
    {
        if (is_string($warehouse)) {
            $warehouse = $warehouse !== '' ? Warehouse::find($warehouse) : null;
        }
        if (! $warehouse) {
            return null;
        }
        $area = self::areaForWarehouse($warehouse);
        if (! $area) {
            return null;
        }

        return AreaCatalog::where('branch_id', $area->id)->first();
    }

    /**
     * Product ids a shop warehouse may sell. Null means no Area catalog is set
     * (legacy: all products); an empty array means the catalog has no items yet.
     */
    public static function allowedProductIdsForWarehouse(Warehouse|string|null $warehouse): ?array
    {
        $catalog = self::catalogForWarehouse($warehouse);
        if (! $catalog) {
            return null;
        }
        $items = is_array($catalog->items) ? $catalog->items : [];
        $ids = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = $item['product_id'] ?? $item['productId'] ?? null;
            if ($id !== null && $id !== '') {
                $ids[] = (string) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** Price groups owned by an Area catalog (locked in Settings → Price Groups). */
    public static function lockedGroups(): array
    {
        return AreaCatalog::query()
            ->where('price_group', '<>', '')
            ->pluck('price_group')
            ->map(fn ($group) => (string) $group)
            ->unique()
            ->values()
            ->all();
    }

    public static function isLockedGroup(?string $group): bool
    {
        $group = (string) ($group ?? '');

        return $group !== '' && in_array($group, self::lockedGroups(), true);
    }
}
