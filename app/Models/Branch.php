<?php

namespace App\Models;

use App\Support\BranchTree;
use Illuminate\Validation\ValidationException;

class Branch extends Model
{
    use Concerns\Audited;

    protected static function booted(): void
    {
        static::saving(function (self $branch): void {
            $kind = (string) ($branch->kind ?? '');
            if ($kind === '') {
                $kind = 'branch';
                $branch->kind = $kind;
            }
            if (! in_array($kind, BranchTree::KINDS, true)) {
                throw ValidationException::withMessages(['kind' => 'Unknown branch kind.']);
            }
            if ($kind === 'unit') {
                $unitType = (string) ($branch->unit_type ?? '');
                if (! in_array($unitType, BranchTree::UNIT_TYPES, true)) {
                    throw ValidationException::withMessages([
                        'unit_type' => 'A unit must be a Toub or a Shop.',
                    ]);
                }
                $branch->unit_type = $unitType;
            } else {
                $branch->unit_type = null;
            }
            if ($kind === 'area') {
                $areaType = (string) ($branch->area_type ?? '');
                if (! in_array($areaType, BranchTree::AREA_TYPES, true)) {
                    throw ValidationException::withMessages([
                        'area_type' => 'An area must be a Province or Phnom Penh.',
                    ]);
                }
                $branch->area_type = $areaType;
            } else {
                $branch->area_type = null;
            }
            $parentId = $branch->parent_id ?: null;
            if (! $parentId) {
                return; // Existing branches may stay at the top until they are moved.
            }
            if ($kind === 'company') {
                throw ValidationException::withMessages(['parent_id' => 'A company must be the top level.']);
            }
            if ($branch->exists && (string) $parentId === (string) $branch->id) {
                throw ValidationException::withMessages(['parent_id' => 'A branch cannot be its own parent.']);
            }
            $parent = self::find($parentId);
            if (! $parent) {
                throw ValidationException::withMessages(['parent_id' => 'The parent branch does not exist.']);
            }
            $expected = BranchTree::PARENT_KIND[$kind];
            if ($expected !== null && BranchTree::kindOf($parent) !== $expected) {
                throw ValidationException::withMessages([
                    'parent_id' => "A {$kind} must belong under a {$expected}.",
                ]);
            }
            if ($branch->exists) {
                $below = BranchTree::descendantIds((string) $branch->id, self::all());
                if (in_array((string) $parent->id, $below, true)) {
                    throw ValidationException::withMessages(['parent_id' => 'A branch cannot be moved under its own child.']);
                }
            }
        });
    }
}
