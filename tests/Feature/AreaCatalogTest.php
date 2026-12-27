<?php

namespace Tests\Feature;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\PriceChange;
use App\Models\PriceGroup;
use App\Models\ProductPrice;
use App\Models\User;
use App\Models\UserGroup;

/**
 * Step 2: a Level 2 Unit assigns categories, products and prices to a
 * Level 3 Area. The area prices sit in product_prices under the area's
 * own price group; shops and sales stay separate per branch.
 */
class AreaCatalogTest extends ApiTestCase
{
    /** Unit with two areas and one shop per area. */
    private function buildTree(): array
    {
        $company = Branch::create(['name' => 'Choronai Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $areaA = Branch::create(['name' => 'Kandal', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $areaB = Branch::create(['name' => 'Phnom Penh', 'kind' => 'area', 'area_type' => 'phnom_penh', 'parent_id' => $unit->id]);

        return compact('company', 'unit', 'areaA', 'areaB');
    }

    private function assign(Branch $area, array $categories, array $items)
    {
        return $this->putJson("/api/v1/catalog/areas/{$area->id}", [
            'categories' => $categories,
            'items' => $items,
        ]);
    }

    public function test_owner_assigns_categories_products_and_prices_to_an_area(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        $catfish = $this->product('FISH-001');
        // Another shop group price must not be touched by the area assignment.
        ProductPrice::create(['product_id' => $beef->id, 'price_group' => 'Wholesale', 'price' => 30000]);

        $this->actingAsUser('admin021');
        $response = $this->assign($tree['areaA'], ['Meat', 'Fish'], [
            ['productId' => $beef->id, 'price' => 33000],
            ['productId' => $catfish->id, 'price' => 15000],
        ])->assertOk();

        $group = $response->json('priceGroup');
        $this->assertStringStartsWith('Area · Kandal', $group);
        $this->assertSame('Kandal', Branch::find($response->json('branchId'))->name);
        $this->assertSame(['Meat', 'Fish'], $response->json('categories'));
        $this->assertSame($beef->id, $response->json('items.0.productId'));
        $this->assertSame(33000, $response->json('items.0.price'));

        $this->assertDatabaseHas('area_catalogs', ['branch_id' => $tree['areaA']->id, 'price_group' => $group]);
        $this->assertDatabaseHas('price_groups', ['name' => $group]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 33000]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $catfish->id, 'price_group' => $group, 'price' => 15000]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => 'Wholesale', 'price' => 30000]);

        $changes = PriceChange::where('actor', 'admin021')->where('name', 'like', '%'.$group)->get();
        $this->assertCount(2, $changes);
        $this->assertDatabaseHas('price_changes', [
            'product_id' => $beef->id,
            'name' => $beef->name.' · '.$group,
            'old_price' => 0,
            'new_price' => 33000,
        ]);
    }

    public function test_updating_area_catalog_changes_and_removes_prices_only_in_its_group(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        $catfish = $this->product('FISH-001');
        ProductPrice::create(['product_id' => $catfish->id, 'price_group' => 'Default', 'price' => 14000]);

        $this->actingAsUser('admin021');
        $first = $this->assign($tree['areaA'], ['Meat', 'Fish'], [
            ['productId' => $beef->id, 'price' => 33000],
            ['productId' => $catfish->id, 'price' => 15000],
        ])->assertOk();
        $group = $first->json('priceGroup');

        $second = $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 34000],
        ])->assertOk();

        $this->assertSame($group, $second->json('priceGroup'));
        $this->assertSame(1, AreaCatalog::where('branch_id', $tree['areaA']->id)->count());
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 34000]);
        $this->assertDatabaseMissing('product_prices', ['product_id' => $catfish->id, 'price_group' => $group]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $catfish->id, 'price_group' => 'Default', 'price' => 14000]);

        $this->assertDatabaseHas('price_changes', [
            'product_id' => $beef->id,
            'name' => $beef->name.' · '.$group,
            'old_price' => 33000,
            'new_price' => 34000,
        ]);
        $this->assertDatabaseHas('price_changes', [
            'product_id' => $catfish->id,
            'name' => $catfish->name.' · '.$group,
            'old_price' => 15000,
            'new_price' => 0,
        ]);
    }

    public function test_each_area_gets_its_own_price_group_and_prices(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        $catfish = $this->product('FISH-001');

        $this->actingAsUser('admin021');
        $a = $this->assign($tree['areaA'], ['Meat', 'Fish'], [
            ['productId' => $beef->id, 'price' => 33000],
            ['productId' => $catfish->id, 'price' => 15000],
        ])->assertOk();
        $b = $this->assign($tree['areaB'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 35000],
        ])->assertOk();

        $this->assertNotSame($a->json('priceGroup'), $b->json('priceGroup'));
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $a->json('priceGroup'), 'price' => 33000]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $b->json('priceGroup'), 'price' => 35000]);
    }

    public function test_a_colliding_area_price_group_name_gets_a_suffix(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        PriceGroup::create(['name' => 'Area · Kandal']);

        $this->actingAsUser('admin021');
        $response = $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk();

        $this->assertSame('Area · Kandal 2', $response->json('priceGroup'));
        $this->assertDatabaseHas('price_groups', ['name' => 'Area · Kandal']);
        $this->assertDatabaseHas('price_groups', ['name' => 'Area · Kandal 2']);
    }

    public function test_invalid_assignments_are_rejected(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');

        $this->actingAsUser('admin021');

        // Fish product while only Meat is assigned.
        $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $this->product('FISH-001')->id, 'price' => 15000],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

        // Price must be at least 1 riel.
        $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 0],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.price');

        // Same product twice.
        $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 33000],
            ['productId' => $beef->id, 'price' => 34000],
        ])->assertStatus(422);

        // Unknown category code.
        $this->assign($tree['areaA'], ['Unknown'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertStatus(422)->assertJsonValidationErrors('categories.0');

        // A Level 2 Unit cannot receive an area catalog.
        $this->assign($tree['unit'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertStatus(422);

        $this->assertSame(0, AreaCatalog::count());
    }

    public function test_catalog_assign_permission_is_required(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        $payload = [
            'categories' => ['Meat'],
            'items' => [['productId' => $beef->id, 'price' => 33000]],
        ];

        $this->actingAsUser('cashier01');
        $this->putJson("/api/v1/catalog/areas/{$tree['areaA']->id}", $payload)->assertForbidden();
        $this->assertSame(0, AreaCatalog::count());

        $group = UserGroup::create(['name' => 'area-pricing', 'permissions' => ['catalog.assign']]);
        User::where('username', 'cashier01')->update(['group_id' => $group->id]);
        $this->actingAsUser('cashier01');
        $this->putJson("/api/v1/catalog/areas/{$tree['areaA']->id}", $payload)->assertOk();
        $this->assertSame(1, AreaCatalog::count());
    }

    public function test_area_catalog_cannot_be_changed_through_generic_crud(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');

        $this->actingAsUser('admin021');
        $group = $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk()->json('priceGroup');
        $catalog = AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail();

        $this->patchJson("/api/v1/area-catalogs/{$catalog->id}", [
            'price_group' => 'Hacked', 'items' => [],
        ])->assertStatus(405);
        $this->postJson('/api/v1/area-catalogs', [
            'branch_id' => $tree['areaB']->id,
        ])->assertStatus(405);
        $this->deleteJson("/api/v1/area-catalogs/{$catalog->id}")->assertStatus(405);
        $this->assertSame($group, $catalog->fresh()->price_group);
        $this->assertDatabaseHas('product_prices', [
            'product_id' => $beef->id, 'price_group' => $group, 'price' => 33000,
        ]);
    }

    public function test_area_catalog_is_in_the_workspace_snapshot(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');

        $this->actingAsUser('admin021');
        $group = $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk()->json('priceGroup');

        // Sales staff can read the catalog snapshot (products.view).
        $this->actingAsUser('cashier01');
        $rows = $this->getJson('/api/v1/frontend/workspace')->assertOk()
            ->json('data.choronai-areaCatalogs-v1');
        $this->assertCount(1, $rows);
        $this->assertSame($tree['areaA']->id, $rows[0]['branchId']);
        $this->assertSame($group, $rows[0]['priceGroup']);
        $this->assertSame(['Meat'], $rows[0]['categories']);
        $this->assertSame($beef->id, $rows[0]['items'][0]['productId']);
        $this->assertSame(33000, $rows[0]['items'][0]['price']);
    }

    public function test_area_catalog_save_sends_a_delta_to_open_tabs(): void
    {
        $tree = $this->buildTree();
        $beef = $this->product('MEAT-001');
        $catfish = $this->product('FISH-001');

        $this->actingAsUser('admin021');
        $before = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('revision');

        $group = $this->assign($tree['areaA'], ['Meat', 'Fish'], [
            ['productId' => $beef->id, 'price' => 33000],
            ['productId' => $catfish->id, 'price' => 15000],
        ])->assertOk()->json('priceGroup');

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertSame($before + 1, $delta['revision']);
        $this->assertSame([], $delta['full']);
        $this->assertSame($tree['areaA']->id, $delta['data']['choronai-areaCatalogs-v1'][0]['branchId']);
        $this->assertSame($group, $delta['data']['choronai-areaCatalogs-v1'][0]['priceGroup']);
        $catalogIds = array_column($delta['data']['choronai-next-catalog-v1'], 'id');
        $expected = [$beef->id, $catfish->id];
        sort($catalogIds);
        sort($expected);
        $this->assertSame($expected, $catalogIds);
        $beefRow = collect($delta['data']['choronai-next-catalog-v1'])->firstWhere('id', $beef->id);
        $this->assertContains($group, array_column($beefRow['prices'] ?? [], 'group'));
        $this->assertCount(2, $delta['data']['choronai-next-price-history-v1']);
        $this->assertSame($group, $delta['data']['choronai-priceGroups-v1'][0]['name']);
        $this->assertDatabaseMissing('workspace_changes', ['revision' => $before + 1, 'collection' => '*']);
        $this->assertDatabaseMissing('workspace_changes', ['revision' => $before + 1, 'op' => 'reset']);

        // A second save removes the catfish price: its row, the changed beef
        // price and both history rows are sent; the existing price group is
        // not reported again.
        $second = $this->assign($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 34000],
        ])->assertOk();
        $this->assertSame($group, $second->json('priceGroup'));
        $next = $this->getJson('/api/v1/frontend/workspace?since='.($before + 1))->assertOk()->json();
        $this->assertTrue($next['delta']);
        $this->assertArrayNotHasKey('reset', $next);
        $ids = array_column($next['data']['choronai-next-catalog-v1'], 'id');
        sort($ids);
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertCount(2, $next['data']['choronai-next-price-history-v1']);
        $this->assertArrayNotHasKey('choronai-priceGroups-v1', $next['data']);
        $this->assertDatabaseMissing('workspace_changes', ['revision' => $before + 2, 'collection' => '*']);
    }
}
