<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;
use Illuminate\Validation\ValidationException;

/**
 * Company tree (company → unit → area → branch): permission ticks on a
 * non-branch node grant every selling branch below it, and a branch can only
 * be moved under the right kind of parent.
 */
class BranchTreeTest extends ApiTestCase
{
    /** Unit with two areas, each holding one shop with its own warehouse. */
    private function buildTree(): array
    {
        $company = Branch::create(['name' => 'Choronai Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $areaA = Branch::create(['name' => 'Kandal', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $areaB = Branch::create(['name' => 'Phnom Penh', 'kind' => 'area', 'area_type' => 'phnom_penh', 'parent_id' => $unit->id]);
        $shopA = Branch::create(['name' => 'Shop A', 'kind' => 'branch', 'parent_id' => $areaA->id]);
        $shopB = Branch::create(['name' => 'Shop B', 'kind' => 'branch', 'parent_id' => $areaB->id]);

        $wa = Warehouse::create(['code' => 'WA', 'name' => 'Shop A warehouse', 'type' => 'branch', 'branch_id' => $shopA->id]);
        $wb = Warehouse::create(['code' => 'WB', 'name' => 'Shop B warehouse', 'type' => 'branch', 'branch_id' => $shopB->id]);

        return compact('company', 'unit', 'areaA', 'areaB', 'shopA', 'shopB', 'wa', 'wb');
    }

    private function saleIn(Warehouse $warehouse, string $reference): Sale
    {
        return Sale::create([
            'reference' => $reference, 'date' => now(),
            'warehouse_id' => $warehouse->id,
            'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed',
        ]);
    }

    private function staffTicking(array $ticks): User
    {
        $group = UserGroup::updateOrCreate(
            ['name' => 'area-manager'],
            ['description' => 'Area manager', 'permissions' => ['sales.view', ...array_map(fn ($id) => "branches.{$id}", $ticks)]],
        );
        User::where('username', 'cashier01')->update(['group_id' => $group->id, 'branch' => '']);

        return User::where('username', 'cashier01')->firstOrFail();
    }

    public function test_tick_on_area_grants_only_its_shop(): void
    {
        $tree = $this->buildTree();
        $this->saleIn($tree['wa'], 'SALE/A/1');
        $this->saleIn($tree['wb'], 'SALE/B/1');
        $this->saleIn($this->warehouse('CEN'), 'SALE/CEN/1');

        $user = $this->staffTicking([$tree['areaA']->id]);

        $this->assertSame([$tree['shopA']->id], $user->groupBranchIds());
        $this->assertTrue($user->mayUseWarehouse($tree['wa']->id));
        $this->assertFalse($user->mayUseWarehouse($tree['wb']->id));
        $this->assertFalse($user->mayUseWarehouse($this->warehouse('CEN')->id));

        $this->actingAsUser('cashier01');
        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $this->assertSame(['SALE/A/1'], array_column($data['choronai-sales-v1'], 'reference'));
    }

    public function test_tick_on_unit_or_company_grants_every_branch_below(): void
    {
        $tree = $this->buildTree();
        $this->saleIn($tree['wa'], 'SALE/A/1');
        $this->saleIn($tree['wb'], 'SALE/B/1');
        $this->saleIn($this->warehouse('CEN'), 'SALE/CEN/1');

        $unitUser = $this->staffTicking([$tree['unit']->id]);
        $ids = $unitUser->groupBranchIds();
        sort($ids);
        $expected = [$tree['shopA']->id, $tree['shopB']->id];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertTrue($unitUser->mayUseWarehouse($tree['wa']->id));
        $this->assertTrue($unitUser->mayUseWarehouse($tree['wb']->id));
        $this->assertFalse($unitUser->mayUseWarehouse($this->warehouse('CEN')->id));

        $centralArea = Branch::create(['name' => 'Central area', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $tree['unit']->id]);
        Branch::where('name', 'Central')->update(['parent_id' => $centralArea->id]);

        $user = $this->staffTicking([$tree['company']->id]);
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('CEN')->id));

        $this->actingAsUser('cashier01');
        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $references = array_column($data['choronai-sales-v1'], 'reference');
        sort($references);
        $this->assertSame(['SALE/A/1', 'SALE/B/1', 'SALE/CEN/1'], $references);
    }

    public function test_branch_field_name_also_follows_the_tree(): void
    {
        $tree = $this->buildTree();
        $main = $this->warehouse('MAIN');
        $this->saleIn($tree['wa'], 'SALE/A/1');
        $this->saleIn($tree['wb'], 'SALE/B/1');
        $this->saleIn($this->warehouse('CEN'), 'SALE/CEN/1');

        $group = UserGroup::create(['name' => 'unit-only', 'permissions' => ['sales.view']]);
        User::where('username', 'cashier01')->update(['group_id' => $group->id, 'branch' => 'Choronai Toub']);
        $user = User::where('username', 'cashier01')->firstOrFail();

        $this->assertTrue($user->mayUseWarehouse($tree['wa']->id));
        $this->assertTrue($user->mayUseWarehouse($tree['wb']->id));
        $this->assertFalse($user->mayUseWarehouse($this->warehouse('CEN')->id));
        $this->assertFalse($user->mayUseWarehouse($main->id));

        $this->actingAsUser('cashier01');
        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $references = array_column($data['choronai-sales-v1'], 'reference');
        sort($references);
        $this->assertSame(['SALE/A/1', 'SALE/B/1'], $references);
    }

    public function test_a_tick_on_a_node_with_no_shops_grants_nothing(): void
    {
        $tree = $this->buildTree();
        $emptyArea = Branch::create(['name' => 'Empty area', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $tree['unit']->id]);
        $user = $this->staffTicking([$emptyArea->id]);

        $this->assertSame([], $user->groupBranchIds());
        $this->assertFalse($user->mayUseWarehouse($tree['wa']->id));
        $this->assertFalse($user->mayUseWarehouse($this->warehouse('CEN')->id));
    }

    public function test_parent_kind_and_cycle_are_enforced(): void
    {
        $tree = $this->buildTree();

        $this->expectException(ValidationException::class);
        Branch::create(['name' => 'Wrong parent', 'kind' => 'branch', 'parent_id' => $tree['unit']->id]);
    }

    public function test_company_cannot_have_a_parent(): void
    {
        $tree = $this->buildTree();

        $this->expectException(ValidationException::class);
        Branch::create(['name' => 'Second company', 'kind' => 'company', 'parent_id' => $tree['company']->id]);
    }

    public function test_a_node_cannot_be_moved_under_its_own_child(): void
    {
        $tree = $this->buildTree();

        $this->expectException(ValidationException::class);
        $tree['unit']->update(['parent_id' => $tree['areaA']->id]);
    }

    public function test_existing_branch_without_parent_still_works(): void
    {
        $legacy = Branch::create(['name' => 'Legacy shop']);
        $this->assertSame('branch', $legacy->fresh()->kind);
        $this->assertNull($legacy->fresh()->parent_id);
    }

    public function test_toub_and_shop_are_separate_units_with_separate_scopes(): void
    {
        $tree = $this->buildTree();
        $shopUnit = Branch::create([
            'name' => 'Choronai Shop', 'kind' => 'unit', 'unit_type' => 'shop',
            'parent_id' => $tree['company']->id,
        ]);
        $shopArea = Branch::create([
            'name' => 'Battambang', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $shopUnit->id,
        ]);
        $shopBranch = Branch::create([
            'name' => 'Shop D', 'kind' => 'branch', 'parent_id' => $shopArea->id,
        ]);
        Warehouse::create([
            'code' => 'WD', 'name' => 'Shop D warehouse', 'type' => 'branch', 'branch_id' => $shopBranch->id,
        ]);
        $this->saleIn($tree['wa'], 'SALE/A/1');
        $this->saleIn($this->warehouse('WD'), 'SALE/D/1');

        $toubUser = $this->staffTicking([$tree['unit']->id]);
        $this->assertNotContains($shopBranch->id, $toubUser->groupBranchIds());
        $this->assertContains($tree['shopA']->id, $toubUser->groupBranchIds());

        $shopUser = $this->staffTicking([$shopUnit->id]);
        $ids = $shopUser->groupBranchIds();
        $this->assertSame([$shopBranch->id], $ids);
        $this->assertNotContains($tree['shopA']->id, $ids);

        $this->actingAsUser('cashier01');
        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $this->assertSame(['SALE/D/1'], array_column($data['choronai-sales-v1'], 'reference'));
    }

    public function test_unit_requires_toub_or_shop_and_other_kinds_clear_it(): void
    {
        $company = Branch::create(['name' => 'Co', 'kind' => 'company']);

        try {
            Branch::create(['name' => 'No type', 'kind' => 'unit', 'parent_id' => $company->id]);
            $this->fail('A unit without a type must be refused.');
        } catch (ValidationException) {
            // expected
        }

        $unit = Branch::create([
            'name' => 'Shop Unit', 'kind' => 'unit', 'unit_type' => 'shop', 'parent_id' => $company->id,
        ]);
        $this->assertSame('shop', $unit->fresh()->unit_type);

        $unit->update(['name' => 'Renamed Shop']);
        $this->assertSame('shop', $unit->fresh()->unit_type);

        $area = Branch::create([
            'name' => 'Area', 'kind' => 'area', 'area_type' => 'province',
            'unit_type' => 'toub', 'parent_id' => $unit->id,
        ]);
        $this->assertSame('province', $area->fresh()->area_type);
        $this->assertNull($area->fresh()->unit_type);

        try {
            Branch::create([
                'name' => 'No area type', 'kind' => 'area', 'parent_id' => $unit->id,
            ]);
            $this->fail('An area without a type must be refused.');
        } catch (ValidationException) {
            // expected
        }
    }
}
