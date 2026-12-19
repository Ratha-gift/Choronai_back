<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Support\Collection;

/**
 * The management tree stored in the branches table:
 * company → unit → area → branch (the shops).
 * Everything below a node is found once in memory, never by querying per row.
 */
class BranchTree
{
    public const KINDS = ['company', 'unit', 'area', 'branch'];

    /** Level 2 units are either a Toub (stall) or a Shop. */
    public const UNIT_TYPES = ['toub', 'shop'];

    /** Level 3 areas are either a Province or Phnom Penh. */
    public const AREA_TYPES = ['province', 'phnom_penh'];

    /** The parent kind each kind must sit under (null = top level). */
    public const PARENT_KIND = [
        'company' => null,
        'unit' => 'company',
        'area' => 'unit',
        'branch' => 'area',
    ];

    public static function kindOf(Branch $branch): string
    {
        $kind = (string) ($branch->kind ?? '');

        return in_array($kind, self::KINDS, true) ? $kind : 'branch';
    }

    public static function unitTypeOf(Branch $branch): ?string
    {
        $type = (string) ($branch->unit_type ?? '');

        return in_array($type, self::UNIT_TYPES, true) ? $type : null;
    }

    public static function areaTypeOf(Branch $branch): ?string
    {
        $type = (string) ($branch->area_type ?? '');

        return in_array($type, self::AREA_TYPES, true) ? $type : null;
    }

    /** The node itself and every node below it (cycle-safe). */
    public static function descendantIds(string $rootId, Collection $branches): array
    {
        $children = [];
        foreach ($branches as $branch) {
            $parent = $branch->parent_id ?: null;
            if ($parent) {
                $children[(string) $parent][] = (string) $branch->id;
            }
        }
        $out = [];
        $seen = [];
        $stack = [(string) $rootId];
        while ($stack) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $id;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $out;
    }

    /**
     * Selling branches (kind "branch") below the given node ids, including
     * the nodes themselves when they are branches. Empty when none match.
     */
    public static function sellingBranchIds(array $nodeIds, ?Collection $branches = null): array
    {
        $branches ??= Branch::all();
        $byId = $branches->keyBy('id');
        $out = [];
        foreach ($nodeIds as $nodeId) {
            if (! $byId->has($nodeId)) {
                continue;
            }
            foreach (self::descendantIds((string) $nodeId, $branches) as $id) {
                $row = $byId->get($id);
                if ($row && self::kindOf($row) === 'branch') {
                    $out[] = $id;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
