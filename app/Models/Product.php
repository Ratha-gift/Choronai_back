<?php

namespace App\Models;

use App\Support\Promotions;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes, Concerns\Audited;

    protected $casts = [
        'alert_quantity' => 'float',
        'gallery' => 'array',
        'custom_fields' => 'array',
        'promotions' => 'array',
        'promo_start' => 'date:Y-m-d',
        'promo_end' => 'date:Y-m-d',
    ];

    /** @return array<int, array{price: int, start: ?string, end: ?string, group: ?string, branch_id: ?string}> */
    public function promotionList(): array
    {
        return Promotions::listFor($this);
    }

    public function comboItems(): HasMany
    {
        return $this->hasMany(ComboItem::class, 'combo_id');
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(ProductSupplier::class);
    }

    public function stockLevels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    public function priceChanges(): HasMany
    {
        return $this->hasMany(PriceChange::class)->orderByDesc('at');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /**
     * A list (not a map) so the response's camelCase conversion leaves the
     * price group names untouched; "Default" would become "default" as a key.
     */
    public function priceGroups(): array
    {
        $rows = $this->relationLoaded('prices') ? $this->prices : $this->prices()->get();

        return $rows->map(fn (ProductPrice $row) => [
            'group' => $row->price_group,
            'price' => (int) $row->price,
        ])->values()->all();
    }

    /**
     * Frontend `Product` shape; `quantity` is the stock in one warehouse or in
     * all. With a price group the selling price becomes that group's price.
     * A stock scope (warehouse ids) keeps branch-limited staff from seeing
     * other warehouses' quantities through `quantity` and `stock`.
     */
    public function toApi(?string $warehouseId = null, ?string $priceGroup = null, ?array $stockScope = null): array
    {
        $levels = $this->relationLoaded('stockLevels') ? $this->stockLevels : $this->stockLevels()->get();
        if ($stockScope !== null) {
            $allowed = array_flip(array_map('strval', $stockScope));
            $levels = $levels->filter(fn ($level) => isset($allowed[(string) $level->warehouse_id]))->values();
        }
        $quantity = $warehouseId
            ? (float) ($levels->firstWhere('warehouse_id', $warehouseId)?->quantity ?? 0)
            : (float) $levels->sum('quantity');
        $groupPrices = collect($this->priceGroups())->pluck('price', 'group');
        $price = $priceGroup !== null && $priceGroup !== '' && $groupPrices->has($priceGroup)
            ? (int) $groupPrices[$priceGroup]
            : (int) $this->price;

        return [
            ...collect($this->attributesToArray())->except(['promo_price', 'promo_start', 'promo_end', 'stock_levels', 'combo_items', 'suppliers', 'deleted_at'])->all(),
            'price' => $price,
            'prices' => $this->priceGroups(),
            'promotions' => $this->promotionList(),
            'quantity' => round($quantity, 3),
            'stock' => $levels->mapWithKeys(fn ($level) => [$level->warehouse_id => (float) $level->quantity]),
            'promotion' => $this->promo_price === null ? null : [
                'price' => $this->promo_price,
                'start' => $this->promo_start?->format('Y-m-d'),
                'end' => $this->promo_end?->format('Y-m-d'),
                'group' => $this->promo_price_group ?: null,
            ],
            'combo_items' => $this->comboItems->map->only(['product_id', 'quantity', 'price'])->values(),
            'suppliers' => $this->suppliers->map->only(['supplier', 'part_number', 'price'])->values(),
        ];
    }
}
