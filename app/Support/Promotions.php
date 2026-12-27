<?php

namespace App\Support;

use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Promotion entries live in products.promotions as a list:
 * {price, start, end, group, branch_id}. `branch_id` limits the promotion to
 * one Level 3 Area, `group` to one price group, both empty to every shop.
 * Null products.promotions falls back to the old single promo_* columns.
 */
class Promotions
{
    /** @return array<int, array{price: int, start: ?string, end: ?string, group: ?string, branch_id: ?string}> */
    public static function normalize(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }
            $price = (int) ($row['price'] ?? 0);
            if ($price <= 0) {
                continue;
            }
            $group = trim((string) ($row['group'] ?? ''));
            $branchId = trim((string) ($row['branch_id'] ?? $row['branchId'] ?? ''));
            $out[] = [
                'price' => $price,
                'start' => self::date($row['start'] ?? null),
                'end' => self::date($row['end'] ?? null),
                'group' => $group !== '' ? $group : null,
                'branch_id' => $branchId !== '' ? $branchId : null,
            ];
        }

        return $out;
    }

    /** @return array<int, array{price: int, start: ?string, end: ?string, group: ?string, branch_id: ?string}> */
    public static function listFor(Product $product): array
    {
        $stored = $product->promotions;
        if (is_array($stored)) {
            return self::normalize($stored);
        }

        return self::legacyFor($product);
    }

    /** The old promo_* columns presented as a one-entry list. */
    public static function legacyFor(Product $product): array
    {
        if ($product->promo_price === null || (int) $product->promo_price <= 0) {
            return [];
        }

        return self::normalize([[
            'price' => $product->promo_price,
            'start' => $product->promo_start,
            'end' => $product->promo_end,
            'group' => $product->promo_price_group ?: null,
            'branch_id' => null,
        ]]);
    }

    /** The promo price that wins for a shop on a date (specific Area > Group > All). */
    public static function priceFor(Product $product, string $priceGroup, ?string $areaId, CarbonInterface|string|null $date = null): ?int
    {
        $day = $date instanceof CarbonInterface
            ? $date->format('Y-m-d')
            : ($date ? Carbon::parse($date)->format('Y-m-d') : now()->format('Y-m-d'));
        $best = null;
        $bestRank = -1;
        foreach (self::listFor($product) as $promo) {
            if ($promo['price'] <= 0) {
                continue;
            }
            if ($promo['start'] && $promo['start'] > $day) {
                continue;
            }
            if ($promo['end'] && $promo['end'] < $day) {
                continue;
            }
            if ($promo['branch_id']) {
                if (! $areaId || (string) $areaId !== $promo['branch_id']) {
                    continue;
                }
                $rank = 2;
            } elseif ($promo['group']) {
                if ($promo['group'] !== $priceGroup) {
                    continue;
                }
                $rank = 1;
            } else {
                $rank = 0;
            }
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $promo['price'];
            }
        }

        return $best;
    }

    /** The promotion every shop gets (for the customer app). */
    public static function globalFor(Product $product): ?array
    {
        foreach (self::listFor($product) as $promo) {
            if (! $promo['branch_id'] && ! $promo['group']) {
                return $promo;
            }
        }

        return null;
    }

    /**
     * The old single-column view of a new list: an all-shops promotion first,
     * then one limited to a normal (non-Area) price group. Area-only lists
     * leave the old columns empty.
     */
    public static function legacyProjection(array $list): ?array
    {
        $locked = AreaPricing::lockedGroups();
        $pick = null;
        foreach ($list as $promo) {
            if (! $promo['branch_id'] && ! $promo['group']) {
                $pick = $promo;
                break;
            }
        }
        if (! $pick) {
            foreach ($list as $promo) {
                if (! $promo['branch_id'] && $promo['group'] && ! in_array($promo['group'], $locked, true)) {
                    $pick = $promo;
                    break;
                }
            }
        }
        if (! $pick) {
            return null;
        }

        return [
            'price' => $pick['price'],
            'start' => $pick['start'],
            'end' => $pick['end'],
            'group' => $pick['group'],
        ];
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        try {
            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
