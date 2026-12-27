<?php

namespace Tests\Feature;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PriceChange;
use App\Models\PriceGroup;
use App\Models\ProductPrice;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;
use Illuminate\Support\Str;

class PromotionScopeTest extends ApiTestCase
{
    /** Company → Unit → two Areas → one shop under each Area. */
    private function orgTree(): array
    {
        $company = Branch::create(['name' => 'Choronai Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $areaA = Branch::create(['name' => 'Kandal', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $areaB = Branch::create(['name' => 'Phnom Penh', 'kind' => 'area', 'area_type' => 'phnom_penh', 'parent_id' => $unit->id]);
        $shopA = Branch::create(['name' => 'Kandal Shop', 'kind' => 'branch', 'parent_id' => $areaA->id]);
        $shopB = Branch::create(['name' => 'Phnom Penh Shop', 'kind' => 'branch', 'parent_id' => $areaB->id]);

        return compact('company', 'unit', 'areaA', 'areaB', 'shopA', 'shopB');
    }

    private function shopTree(): array
    {
        $tree = $this->orgTree();
        $warehouseA = Warehouse::create([
            'code' => 'KDA', 'name' => 'Kandal Shop warehouse', 'type' => 'branch', 'branch_id' => $tree['shopA']->id,
        ]);
        $warehouseB = Warehouse::create([
            'code' => 'PP', 'name' => 'Phnom Penh Shop warehouse', 'type' => 'branch', 'branch_id' => $tree['shopB']->id,
        ]);

        return [...$tree, 'warehouseA' => $warehouseA, 'warehouseB' => $warehouseB];
    }

    private function assignArea(Branch $area, array $categories, array $items)
    {
        return $this->putJson("/api/v1/catalog/areas/{$area->id}", [
            'categories' => $categories,
            'items' => $items,
        ]);
    }

    private function stockAt(string $sku, Warehouse $warehouse, float $quantity = 100): void
    {
        StockLevel::create([
            'product_id' => $this->product($sku)->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => $quantity,
        ]);
    }

    public function test_a_product_can_have_multiple_scoped_promotions(): void
    {
        $tree = $this->orgTree();
        $beef = $this->product('MEAT-001');
        $this->actingAsUser('admin021');

        $promotions = [
            ['price' => 30000, 'start' => '2026-12-01', 'end' => '2026-12-31'],
            ['price' => 28000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'branchId' => $tree['areaA']->id],
            ['price' => 27000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'group' => 'Wholesale'],
            ['price' => 29000, 'start' => '2027-01-01', 'end' => '2027-01-05', 'branchId' => $tree['areaA']->id],
        ];
        $response = $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => $promotions])->assertOk();
        $response->assertJsonCount(4, 'promotions')
            ->assertJsonPath('promotions.0.price', 30000)
            ->assertJsonPath('promotions.0.branchId', null)
            ->assertJsonPath('promotions.1.branchId', $tree['areaA']->id)
            ->assertJsonPath('promotions.2.group', 'Wholesale')
            ->assertJsonPath('promotions.3.start', '2027-01-01')
            ->assertJsonPath('promotion.price', 30000);

        $beef->refresh();
        $this->assertCount(4, $beef->promotions);
        $this->assertSame(30000, (int) $beef->promo_price);
        $this->assertNull($beef->promo_price_group);

        // Editing other fields without the promotion list keeps all promotions.
        $this->patchJson("/api/v1/products/{$beef->id}", ['name' => 'Fresh beef renamed'])
            ->assertOk()->assertJsonCount(4, 'promotions');
        // An old client sending one promotion cannot overwrite the multi list.
        $this->patchJson("/api/v1/products/{$beef->id}", [
            'promotion' => ['price' => 1000, 'start' => '2026-01-01', 'end' => '2026-01-02'],
        ])->assertOk()->assertJsonCount(4, 'promotions')->assertJsonPath('promotions.0.price', 30000);
        $this->assertSame(30000, (int) $beef->fresh()->promo_price);
        // A price group referenced only by a secondary promotion cannot be deleted.
        $wholesale = PriceGroup::where('name', 'Wholesale')->firstOrFail();
        $this->deleteJson("/api/v1/price-groups/{$wholesale->id}")->assertStatus(409);

        // The old price-group input still works when the product has no multi list.
        $pork = $this->product('MEAT-002');
        $this->patchJson("/api/v1/products/{$pork->id}", [
            'promotion' => ['price' => 22000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'group' => 'Wholesale'],
        ])->assertOk()->assertJsonPath('promotions.0.group', 'Wholesale');
        $this->assertSame('Wholesale', $pork->fresh()->promo_price_group);

        // Overlapping promotions in the same scope are refused.
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 28000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'branchId' => $tree['areaA']->id],
            ['price' => 27000, 'start' => '2026-12-15', 'end' => '2026-12-20', 'branchId' => $tree['areaA']->id],
        ]])->assertStatus(422)->assertJsonValidationErrors('promotions.1');

        // An Area must be a Level 3 node, not a shop.
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 25000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'branchId' => $tree['shopA']->id],
        ]])->assertStatus(422)->assertJsonValidationErrors('promotions.0.branch_id');

        // An Area and a price group cannot be mixed in one entry.
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 25000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'branchId' => $tree['areaA']->id, 'group' => 'Wholesale'],
        ]])->assertStatus(422)->assertJsonValidationErrors('promotions.0.branch_id');

        // End date must not be before start date.
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 25000, 'start' => '2026-12-31', 'end' => '2026-12-01'],
        ]])->assertStatus(422)->assertJsonValidationErrors('promotions.0.end');

        // An Area's price group means that Area.
        PriceGroup::create(['name' => 'Area · Phnom Penh']);
        AreaCatalog::create([
            'branch_id' => $tree['areaB']->id, 'price_group' => 'Area · Phnom Penh',
            'categories' => [], 'items' => [],
        ]);
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 26000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'group' => 'Area · Phnom Penh'],
        ]])->assertOk()
            ->assertJsonPath('promotions.0.branchId', $tree['areaB']->id)
            ->assertJsonPath('promotions.0.group', null);

        // Clearing the list also clears the old single-promotion columns.
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => []])->assertOk()
            ->assertJsonCount(0, 'promotions')
            ->assertJsonPath('promotion', null);
        $beef->refresh();
        $this->assertSame([], $beef->promotions);
        $this->assertNull($beef->promo_price);
    }

    public function test_the_most_specific_promotion_wins_for_each_shop_and_the_server_enforces_it(): void
    {
        $tree = $this->shopTree();
        $beef = $this->product('MEAT-001');
        $this->actingAsUser('admin021');

        $this->assignArea($tree['areaA'], ['Meat'], [['productId' => $beef->id, 'price' => 33000]])->assertOk();
        $this->assignArea($tree['areaB'], ['Meat'], [['productId' => $beef->id, 'price' => 34000]])->assertOk();
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 30000, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString()],
            ['price' => 25000, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString(), 'branchId' => $tree['areaA']->id],
            ['price' => 27000, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString(), 'group' => 'Wholesale'],
        ]])->assertOk();

        $this->stockAt('MEAT-001', $tree['warehouseA']);
        $this->stockAt('MEAT-001', $tree['warehouseB']);

        // Area A: its own promotion wins over the all-shops promotion.
        $this->actingAsUser('cashier01');
        $this->openRegister('KDA');
        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 25000,
        ]]])->assertCreated()->assertJsonPath('needsReview', false);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'price_or_stock_warning']);

        // Sending the all-shops price while Area A has its own is re-priced.
        $wrong = $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 30000,
        ]]])->assertCreated();
        $this->assertSame(25000, (int) $wrong->json('items.0.price'));
        $this->assertTrue($wrong->json('needsReview'));
        $this->assertStringContainsString('price 25000', (string) $wrong->json('reviewReason'));

        // Area B has no own promotion: the all-shops promotion applies.
        $this->actingAsUser('admin021');
        $this->openRegister('PP');
        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 30000,
        ]]])->assertCreated()->assertJsonPath('needsReview', false);

        $areaPrice = $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 25000,
        ]]])->assertCreated();
        $this->assertSame(30000, (int) $areaPrice->json('items.0.price'));
        $this->assertTrue($areaPrice->json('needsReview'));
    }

    public function test_a_group_scoped_promotion_wins_for_a_legacy_price_group_warehouse(): void
    {
        $beef = $this->product('MEAT-001');
        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 30000, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString()],
            ['price' => 27000, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString(), 'group' => 'Wholesale'],
        ]])->assertOk();
        $this->warehouse('MAIN')->update(['price_group' => 'Wholesale']);
        $this->openRegister('MAIN');

        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 27000,
        ]]])->assertCreated()->assertJsonPath('needsReview', false);

        $wrong = $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 30000,
        ]]])->assertCreated();
        $this->assertSame(27000, (int) $wrong->json('items.0.price'));
        $this->assertTrue($wrong->json('needsReview'));
    }

    public function test_legacy_promo_columns_still_work_and_the_customer_app_only_shows_global_promotions(): void
    {
        $beef = $this->product('MEAT-001');
        $pork = $this->product('MEAT-002');
        $beef->update([
            'promo_price' => 31000,
            'promo_start' => now()->subDay()->toDateString(),
            'promo_end' => now()->addDay()->toDateString(),
        ]);

        // Area-only promotion: customers must not see it as a shop-wide price.
        $area = Branch::create([
            'name' => 'Area X', 'kind' => 'area', 'area_type' => 'province',
            'parent_id' => Branch::create(['name' => 'Unit X', 'kind' => 'unit', 'unit_type' => 'toub'])->id,
        ]);
        $beef->update(['promo_price' => null, 'promotions' => [[
            'price' => 25000, 'start' => null, 'end' => null, 'group' => null,
            'branch_id' => $area->id,
        ]]]);
        // A global promotion must be shown as the app-wide price.
        $pork->update(['promo_price' => null, 'promotions' => [[
            'price' => 29000, 'start' => '2026-12-01', 'end' => '2026-12-31', 'group' => null,
            'branch_id' => null,
        ]]]);

        $customer = Customer::where('code', 'CUS0002')->firstOrFail();
        $customer->update(['mobile_password' => 'secret123', 'mobile_enabled' => true]);
        $token = $this->postJson('/api/v1/mobile/customer/login', [
            'phone' => '012 000 111', 'password' => 'secret123',
        ])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $mobile = $this->withToken($token)->getJson('/api/v1/mobile/catalog')->assertOk();
        $rows = collect($mobile->json('products.rows'))->keyBy('id');
        $this->assertNotNull($rows->get($beef->id));
        $this->assertNull($rows->get($beef->id)['promotion']);
        $this->assertSame(29000, $rows->get($pork->id)['promotion']['price']);
    }

    public function test_the_product_api_returns_legacy_promo_columns_as_a_single_list_entry(): void
    {
        $beef = $this->product('MEAT-001');
        $beef->update([
            'promo_price' => 31000,
            'promo_start' => now()->subDay()->toDateString(),
            'promo_end' => now()->addDay()->toDateString(),
        ]);
        $this->actingAsUser('admin021');
        $row = $this->getJson('/api/v1/products/'.$beef->id)->assertOk()->json();
        $this->assertCount(1, $row['promotions']);
        $this->assertSame(31000, $row['promotions'][0]['price']);
        $this->assertSame(31000, $row['promotion']['price']);
    }

    public function test_expired_and_future_promotions_are_not_used_for_sales(): void
    {
        $tree = $this->shopTree();
        $beef = $this->product('MEAT-001');
        $this->actingAsUser('admin021');
        $this->assignArea($tree['areaA'], ['Meat'], [['productId' => $beef->id, 'price' => 33000]])->assertOk();
        $this->patchJson("/api/v1/products/{$beef->id}", ['promotions' => [
            ['price' => 20000, 'start' => now()->subDays(10)->toDateString(), 'end' => now()->subDays(5)->toDateString()],
            ['price' => 21000, 'start' => now()->addDays(2)->toDateString(), 'end' => now()->addDays(3)->toDateString()],
        ]])->assertOk();

        $this->actingAsUser('cashier01');
        $this->stockAt('MEAT-001', $tree['warehouseA']);
        $this->openRegister('KDA');

        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 33000,
        ]]])->assertCreated()->assertJsonPath('needsReview', false);

        $wrong = $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 20000,
        ]]])->assertCreated();
        $this->assertSame(33000, (int) $wrong->json('items.0.price'));
        $this->assertTrue($wrong->json('needsReview'));
    }

    public function test_editing_a_product_without_applies_to_keeps_its_area_membership_and_area_price(): void
    {
        $tree = $this->orgTree();
        $beef = $this->product('MEAT-001');
        $this->actingAsUser('admin021');
        $group = $this->assignArea($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 38000],
        ])->assertOk()->json('priceGroup');

        $this->patchJson("/api/v1/products/{$beef->id}", [
            'name' => 'Fresh beef edited',
            'price' => 35000,
        ])->assertOk();

        $catalog = AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail();
        $this->assertSame([['product_id' => $beef->id, 'price' => 38000]], $catalog->items);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 38000]);
        $this->assertSame(35000, (int) $beef->fresh()->price);
    }

    public function test_creating_a_product_with_applies_to_opens_area_catalogs_and_prices(): void
    {
        $tree = $this->orgTree();
        $this->actingAsUser('admin021');
        $id = (string) Str::uuid();
        $this->postJson('/api/v1/products', [
            'id' => $id,
            'sku' => 'MEAT-050',
            'name' => 'Applied beef',
            'category' => 'Meat',
            'unit' => 'kg',
            'price' => 33000,
            'appliesTo' => [$tree['unit']->id],
        ])->assertCreated();

        $catalogs = AreaCatalog::all()->keyBy('branch_id');
        $this->assertCount(2, $catalogs);
        foreach ([$tree['areaA'], $tree['areaB']] as $area) {
            $catalog = $catalogs[$area->id];
            $group = $catalog->price_group;
            $this->assertStringStartsWith('Area · '.$area->name, $group);
            $this->assertSame(['Meat'], $catalog->categories);
            $this->assertSame([['product_id' => $id, 'price' => 33000]], $catalog->items);
            $this->assertDatabaseHas('price_groups', ['name' => $group]);
            $this->assertDatabaseHas('product_prices', [
                'product_id' => $id, 'price_group' => $group, 'price' => 33000,
            ]);
            $this->assertDatabaseHas('price_changes', [
                'product_id' => $id,
                'name' => 'Applied beef · '.$group,
                'old_price' => 0,
                'new_price' => 33000,
            ]);
        }

        // Selecting the Company covers Areas in another Unit too.
        $unitB = Branch::create(['name' => 'Choronai Toub B', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $tree['company']->id]);
        $areaC = Branch::create(['name' => 'Siem Reap', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unitB->id]);
        $this->patchJson("/api/v1/products/{$id}", [
            'appliesTo' => [$tree['company']->id],
        ])->assertOk();
        $this->assertSame(3, AreaCatalog::count());
        $catalogC = AreaCatalog::where('branch_id', $areaC->id)->firstOrFail();
        $this->assertSame([['product_id' => $id, 'price' => 33000]], $catalogC->items);
        $this->assertDatabaseHas('product_prices', [
            'product_id' => $id, 'price_group' => $catalogC->price_group, 'price' => 33000,
        ]);
    }

    public function test_applying_keeps_existing_area_prices_and_removing_only_touches_that_area(): void
    {
        $tree = $this->orgTree();
        $beef = $this->product('MEAT-001');
        $catfish = $this->product('FISH-001');
        $this->actingAsUser('admin021');

        $a = $this->assignArea($tree['areaA'], ['Meat'], [
            ['productId' => $beef->id, 'price' => 38000],
        ])->assertOk()->json('priceGroup');
        $b = $this->assignArea($tree['areaB'], ['Fish'], [
            ['productId' => $catfish->id, 'price' => 12000],
        ])->assertOk()->json('priceGroup');

        // Applying to the whole Unit adds Area B without overwriting Area A's price.
        $this->patchJson("/api/v1/products/{$beef->id}", [
            'price' => 35000,
            'appliesTo' => [$tree['unit']->id],
        ])->assertOk();

        $catalogA = AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail();
        $catalogB = AreaCatalog::where('branch_id', $tree['areaB']->id)->firstOrFail();
        $this->assertSame($a, $catalogA->price_group);
        $this->assertSame([['product_id' => $beef->id, 'price' => 38000]], $catalogA->items);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $a, 'price' => 38000]);
        $this->assertSame(1, PriceChange::where('product_id', $beef->id)->where('name', 'like', '%'.$a)->count());

        $this->assertSame($b, $catalogB->price_group);
        $this->assertSame(['Fish', 'Meat'], $catalogB->categories);
        $this->assertSame($catfish->id, $catalogB->items[0]['product_id']);
        $this->assertSame(12000, $catalogB->items[0]['price']);
        $this->assertSame($beef->id, $catalogB->items[1]['product_id']);
        $this->assertSame(35000, $catalogB->items[1]['price']);
        $this->assertDatabaseHas('product_prices', ['product_id' => $catfish->id, 'price_group' => $b, 'price' => 12000]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $b, 'price' => 35000]);
        $this->assertDatabaseHas('price_changes', [
            'product_id' => $beef->id,
            'name' => $beef->name.' · '.$b,
            'old_price' => 0,
            'new_price' => 35000,
        ]);

        // Removing Area B deletes only the product's Area B price, keeping the catalog.
        $this->patchJson("/api/v1/products/{$beef->id}", ['appliesTo' => [$tree['areaA']->id]])->assertOk();
        $catalogB->refresh();
        $this->assertSame($b, $catalogB->price_group);
        $this->assertSame([['product_id' => $catfish->id, 'price' => 12000]], $catalogB->items);
        $this->assertDatabaseMissing('product_prices', ['product_id' => $beef->id, 'price_group' => $b]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $catfish->id, 'price_group' => $b, 'price' => 12000]);
        $this->assertDatabaseHas('price_changes', [
            'product_id' => $beef->id,
            'name' => $beef->name.' · '.$b,
            'old_price' => 35000,
            'new_price' => 0,
        ]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $a, 'price' => 38000]);

        // Empty selection removes the product from Area A but keeps both catalogs.
        $this->patchJson("/api/v1/products/{$beef->id}", ['appliesTo' => []])->assertOk();
        $this->assertSame(0, AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail()->items ? count(AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail()->items) : 0);
        $this->assertSame(2, AreaCatalog::count());
        $this->assertDatabaseMissing('product_prices', ['product_id' => $beef->id, 'price_group' => $a]);
    }

    public function test_applying_needs_catalog_assign_permission_when_membership_changes_and_rejects_bad_targets(): void
    {
        $tree = $this->orgTree();
        $group = UserGroup::create([
            'name' => 'product-editor', 'description' => 'Product editor',
            'permissions' => ['products.view', 'products.add', 'products.edit'],
        ]);
        User::where('username', 'cashier01')->update(['group_id' => $group->id]);
        $this->actingAsUser('cashier01');

        $id = (string) Str::uuid();
        $this->postJson('/api/v1/products', [
            'id' => $id, 'sku' => 'MEAT-060', 'name' => 'No permission beef', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 33000, 'appliesTo' => [$tree['areaA']->id],
        ])->assertForbidden();
        $this->assertDatabaseMissing('products', ['id' => $id]);
        $this->assertSame(0, AreaCatalog::count());

        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->postJson('/api/v1/products', [
            'id' => $id, 'sku' => 'MEAT-060', 'name' => 'Applied beef', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 33000, 'appliesTo' => [$tree['areaA']->id],
        ])->assertCreated();

        // Keeping the same selection while editing other fields needs no new permission.
        $this->actingAsUser('cashier01');
        $this->patchJson("/api/v1/products/{$id}", [
            'name' => 'Renamed beef', 'appliesTo' => [$tree['areaA']->id],
        ])->assertOk();
        $this->patchJson("/api/v1/products/{$id}", [
            'appliesTo' => [$tree['areaB']->id],
        ])->assertForbidden();
        $this->assertSame($tree['areaA']->id, AreaCatalog::all()
            ->first(fn (AreaCatalog $catalog) => collect($catalog->items)->contains('product_id', $id))?->branch_id);
        $this->assertSame(1, AreaCatalog::count());

        $this->actingAsUser('admin021');
        // Shops are not organization targets; only Company, Unit and Area are.
        $this->patchJson("/api/v1/products/{$beef->id}", ['appliesTo' => [$tree['shopA']->id]])
            ->assertStatus(422)->assertJsonValidationErrors('appliesTo');
        // A zero selling price cannot be an Area price.
        $zeroId = (string) Str::uuid();
        $this->postJson('/api/v1/products', [
            'id' => $zeroId, 'sku' => 'ZERO-1', 'name' => 'Free beef', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 0, 'appliesTo' => [$tree['areaB']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('appliesTo');
        $this->assertDatabaseMissing('products', ['id' => $zeroId]);
        // The product category must exist before it can be opened in an Area.
        $badCategoryId = (string) Str::uuid();
        $this->postJson('/api/v1/products', [
            'id' => $badCategoryId, 'sku' => 'NOCAT-1', 'name' => 'No category beef', 'category' => 'Missing',
            'unit' => 'kg', 'price' => 33000, 'appliesTo' => [$tree['areaB']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->assertDatabaseMissing('products', ['id' => $badCategoryId]);
    }

    public function test_workspace_product_save_returns_area_catalog_side_rows(): void
    {
        $tree = $this->orgTree();
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'sku' => 'MEAT-070', 'name' => 'Workspace beef', 'type' => 'standard',
            'category' => 'Meat', 'unit' => 'kg', 'price' => 33000, 'cost' => 25000,
            'alertQuantity' => 1, 'image' => '', 'gallery' => [], 'quantity' => 0, 'stockByLocation' => [],
            'promotions' => [[
                'price' => 30000, 'start' => '2026-12-01', 'end' => '2026-12-31',
                'branchId' => null, 'group' => null,
            ]],
            'appliesTo' => [$tree['unit']->id],
        ];
        $created = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [$row], 'remove' => []]]],
        ])->assertOk();

        $product = collect($created->json('data.choronai-next-catalog-v1') ?? [])->firstWhere('id', $id);
        $this->assertNotNull($product);
        $this->assertSame(30000, $product['promotions'][0]['price']);
        $catalogs = collect($created->json('data.choronai-areaCatalogs-v1') ?? []);
        $this->assertCount(2, $catalogs);
        $this->assertNotNull(collect($created->json('data.choronai-next-price-history-v1') ?? [])->firstWhere('productId', $id));
        $this->assertDatabaseHas('area_catalogs', ['branch_id' => $tree['areaA']->id]);
        $this->assertDatabaseHas('area_catalogs', ['branch_id' => $tree['areaB']->id]);

        // Removing one Area returns that catalog row with the product gone.
        $row['appliesTo'] = [$tree['areaA']->id];
        $patched = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $created->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [$row], 'remove' => []]]],
        ])->assertOk();
        $side = collect($patched->json('data.choronai-areaCatalogs-v1') ?? [])->keyBy('branchId');
        $this->assertArrayHasKey($tree['areaB']->id, $side);
        $this->assertSame([], $side[$tree['areaB']->id]['items']);
        $groupB = AreaCatalog::where('branch_id', $tree['areaB']->id)->value('price_group');
        $this->assertDatabaseMissing('product_prices', ['product_id' => $id, 'price_group' => $groupB]);

        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()
            ->json('data.choronai-areaCatalogs-v1');
        $catalogB = collect($fresh)->firstWhere('branchId', $tree['areaB']->id);
        $this->assertSame([], $catalogB['items']);

        // A normal edit that omits applies_to does not change membership or Area prices.
        $row['name'] = 'Workspace beef renamed';
        unset($row['appliesTo']);
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $patched->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [$row], 'remove' => []]]],
        ])->assertOk();
        $catalogA = AreaCatalog::where('branch_id', $tree['areaA']->id)->firstOrFail();
        $this->assertSame([['product_id' => $id, 'price' => 33000]], $catalogA->items);
        $this->assertDatabaseHas('product_prices', ['product_id' => $id, 'price_group' => $catalogA->price_group, 'price' => 33000]);
    }
}
