<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PriceGroup;
use App\Models\ProductPrice;
use App\Models\StockLevel;
use App\Models\Warehouse;
use Illuminate\Support\Str;

/** Option A: a shop warehouse sells at its Area catalog's price group. */
class AreaPricingTest extends ApiTestCase
{
    /** Unit → Area → shop branch with its own warehouse. */
    private function shopUnderArea(string $areaName = 'Kandal', string $warehouseCode = 'KDA'): array
    {
        $company = Branch::create(['name' => 'Choronai Co '.$warehouseCode, 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub '.$warehouseCode, 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $area = Branch::create(['name' => $areaName, 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $shop = Branch::create(['name' => $areaName.' Shop', 'kind' => 'branch', 'parent_id' => $area->id]);
        $warehouse = Warehouse::create([
            'code' => $warehouseCode,
            'name' => $areaName.' Shop warehouse',
            'type' => 'branch',
            'branch_id' => $shop->id,
        ]);

        return compact('company', 'unit', 'area', 'shop', 'warehouse');
    }

    private function assignArea(Branch $area, array $items)
    {
        return $this->putJson("/api/v1/catalog/areas/{$area->id}", [
            'categories' => ['Meat'],
            'items' => $items,
        ]);
    }

    public function test_shop_warehouse_uses_area_catalog_price_then_falls_back_to_legacy_group(): void
    {
        $tree = $this->shopUnderArea();
        $beef = $this->product('MEAT-001');
        $warehouse = $tree['warehouse'];

        // Before an Area catalog exists, the warehouse's own group still works.
        $warehouse->update(['price_group' => 'Wholesale']);
        ProductPrice::create(['product_id' => $beef->id, 'price_group' => 'Wholesale', 'price' => 45000]);

        $this->actingAsUser('admin021');
        $legacy = $this->getJson('/api/v1/products?warehouseId='.$warehouse->id.'&search=MEAT-001')
            ->assertOk()->json('rows.0');
        $this->assertSame(45000, $legacy['price']);

        // Once the Area catalog sets prices, it wins over the legacy warehouse group.
        $group = $this->assignArea($tree['area'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk()->json('priceGroup');

        $listing = $this->getJson('/api/v1/products?warehouseId='.$warehouse->id.'&search=MEAT-001')
            ->assertOk()->json('rows.0');
        $this->assertSame(33000, $listing['price']);

        $single = $this->getJson('/api/v1/products/'.$beef->id.'?warehouseId='.$warehouse->id)
            ->assertOk()->json();
        $this->assertSame(33000, $single['price']);

        // POS bootstrap returns the same effective price for the shop warehouse.
        $bootstrap = $this->getJson('/api/v1/pos/bootstrap?warehouse_id='.$warehouse->id)->assertOk();
        $row = collect($bootstrap->json('products'))->firstWhere('sku', 'MEAT-001');
        $this->assertSame(33000, $row['price']);

        // A warehouse not linked to any shop keeps the old manual group behaviour.
        $this->warehouse('MAIN')->update(['price_group' => 'Wholesale']);
        $main = $this->getJson('/api/v1/products?warehouseId='.$this->warehouse('MAIN')->id.'&search=MEAT-001')
            ->assertOk()->json('rows.0');
        $this->assertSame(45000, $main['price']);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 33000]);
    }

    public function test_a_sale_at_a_shop_warehouse_uses_the_area_price_group(): void
    {
        $tree = $this->shopUnderArea();
        $beef = $this->product('MEAT-001');

        $this->actingAsUser('admin021');
        $group = $this->assignArea($tree['area'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk()->json('priceGroup');

        $this->actingAsUser('cashier01');
        StockLevel::create(['product_id' => $beef->id, 'warehouse_id' => $tree['warehouse']->id, 'quantity' => 100]);
        $this->openRegister('KDA');

        // Correct area price: accepted without a review warning.
        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 33000,
        ]]])->assertCreated();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'price_or_stock_warning']);

        // Product base price is not this shop's selling price: re-priced to 33000.
        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 32000,
        ]]])->assertCreated();
        $audit = \DB::table('audit_logs')->where('action', 'price_or_stock_warning')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('price 33000', $audit->after);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 33000]);
    }

    public function test_area_price_group_is_locked_in_price_groups_and_product_updates(): void
    {
        $tree = $this->shopUnderArea();
        $beef = $this->product('MEAT-001');

        $this->actingAsUser('admin021');
        $group = $this->assignArea($tree['area'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk()->json('priceGroup');
        $priceGroup = PriceGroup::where('name', $group)->firstOrFail();

        $this->patchJson("/api/v1/price-groups/{$priceGroup->id}", ['name' => 'Area · Renamed'])
            ->assertStatus(409);
        $this->deleteJson("/api/v1/price-groups/{$priceGroup->id}")->assertStatus(409);
        $this->assertSame($group, $priceGroup->fresh()->name);

        // Changing an Area group price through the product API is refused.
        $this->patchJson("/api/v1/products/{$beef->id}", [
            'prices' => [['group' => $group, 'price' => 34000]],
        ])->assertStatus(409);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 33000]);

        // Saving the same Area price while editing another group is allowed.
        $this->patchJson("/api/v1/products/{$beef->id}", [
            'prices' => [
                ['group' => $group, 'price' => 33000],
                ['group' => 'Wholesale', 'price' => 31000],
            ],
        ])->assertOk();
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => 'Wholesale', 'price' => 31000]);
        $this->assertDatabaseHas('product_prices', ['product_id' => $beef->id, 'price_group' => $group, 'price' => 33000]);

        $created = $this->postJson('/api/v1/products', [
            'id' => (string) Str::uuid(),
            'sku' => 'MEAT-099',
            'name' => 'Another beef',
            'category' => 'Meat',
            'price' => 60000,
            'prices' => [['group' => $group, 'price' => 50000]],
        ])->assertStatus(409);
        $this->assertDatabaseMissing('products', ['sku' => 'MEAT-099']);
        $this->assertNull($created->json('id'));

        // The catalog keeps its group name even when the last item is removed.
        $this->assignArea($tree['area'], [])->assertOk();
        $this->patchJson("/api/v1/price-groups/{$priceGroup->id}", ['name' => 'Area · Renamed'])
            ->assertStatus(409);
    }

    public function test_shop_warehouse_only_lists_products_allowed_by_its_area_catalog(): void
    {
        $tree = $this->shopUnderArea();
        $beef = $this->product('MEAT-001');
        $warehouse = $tree['warehouse'];

        $this->actingAsUser('admin021');
        $allProducts = $this->getJson('/api/v1/products?warehouseId='.$warehouse->id)
            ->assertOk()->json('total');
        $this->assertGreaterThan(1, $allProducts);

        // Only beef is assigned to the Area: the shop sees just beef.
        $this->assignArea($tree['area'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk();

        $listing = $this->getJson('/api/v1/products?warehouseId='.$warehouse->id)->assertOk();
        $this->assertSame(1, $listing->json('total'));
        $this->assertSame('MEAT-001', $listing->json('rows.0.sku'));

        $hidden = $this->getJson('/api/v1/products?warehouseId='.$warehouse->id.'&search=MEAT-002')->assertOk();
        $this->assertSame(0, $hidden->json('total'));
        $this->assertSame([], $hidden->json('rows'));

        $bootstrap = $this->getJson('/api/v1/pos/bootstrap?warehouse_id='.$warehouse->id)->assertOk();
        $this->assertSame(['MEAT-001'], collect($bootstrap->json('products'))->pluck('sku')->all());

        // Without a warehouse (admin shared master list) every product still shows.
        $shared = $this->getJson('/api/v1/products')->assertOk()->json('total');
        $this->assertSame($allProducts, $shared);

        // Warehouses with no Area catalog keep the old all-products behaviour.
        $main = $this->getJson('/api/v1/products?warehouseId='.$this->warehouse('MAIN')->id)->assertOk()->json('total');
        $this->assertSame($allProducts, $main);

        // A catalog with no items yet hides every product at the shop.
        $this->assignArea($tree['area'], [])->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/products?warehouseId='.$warehouse->id)->assertOk()->json('total'));
        $this->assertSame([], $this->getJson('/api/v1/pos/bootstrap?warehouse_id='.$warehouse->id)->assertOk()->json('products'));
    }

    public function test_a_shop_warehouse_price_group_cannot_be_changed_by_hand(): void
    {
        $tree = $this->shopUnderArea();
        $warehouse = $tree['warehouse'];
        $this->assertSame('Default', $warehouse->fresh()->price_group);

        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/warehouses/{$warehouse->id}", ['priceGroup' => 'Wholesale'])
            ->assertStatus(409);
        $this->assertSame('Default', $warehouse->fresh()->price_group);

        // Saving other warehouse fields (even with the unchanged old group) works.
        $this->patchJson("/api/v1/warehouses/{$warehouse->id}", [
            'priceGroup' => 'Default',
            'phone' => '012 999 888',
        ])->assertOk()->assertJsonPath('phone', '012 999 888');

        // A main/unlinked warehouse still picks its own legacy price group.
        $main = $this->warehouse('MAIN');
        $this->patchJson("/api/v1/warehouses/{$main->id}", ['priceGroup' => 'Wholesale'])
            ->assertOk();
        $this->assertSame('Wholesale', $main->fresh()->price_group);
    }

    public function test_sales_with_products_outside_the_area_catalog_are_flagged_for_review(): void
    {
        $tree = $this->shopUnderArea();
        $beef = $this->product('MEAT-001');
        $pork = $this->product('MEAT-002');

        $this->actingAsUser('admin021');
        $this->assignArea($tree['area'], [
            ['productId' => $beef->id, 'price' => 33000],
        ])->assertOk();

        $this->actingAsUser('cashier01');
        StockLevel::create(['product_id' => $beef->id, 'warehouse_id' => $tree['warehouse']->id, 'quantity' => 50]);
        StockLevel::create(['product_id' => $pork->id, 'warehouse_id' => $tree['warehouse']->id, 'quantity' => 50]);
        $this->openRegister('KDA');

        // Selling a product outside the Area catalog is saved (so offline
        // sales sync) but flagged for review instead of passing silently.
        $created = $this->sell('MEAT-002', 1, ['items' => [[
            'productId' => $pork->id, 'quantity' => 1, 'price' => 26000,
        ]]])->assertCreated();
        $sale = \App\Models\Sale::findOrFail($created->json('id'));
        $this->assertTrue($sale->needs_review);
        $this->assertStringContainsString('Fresh pork', $sale->review_reason);
        $audit = \DB::table('audit_logs')->where('action', 'price_or_stock_warning')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('Fresh pork', $audit->after);

        // An allowed product stays clean, and editing it to add a disallowed
        // product flags the updated sale too.
        $allowed = $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $beef->id, 'quantity' => 1, 'price' => 33000,
        ]]])->assertCreated();
        $this->assertFalse((bool) $allowed->json('needsReview'));

        $this->actingAsUser('admin021');
        $edited = $this->putJson('/api/v1/sales/'.$allowed->json('id'), [
            'items' => [
                ['productId' => $beef->id, 'quantity' => 1, 'price' => 33000],
                ['productId' => $pork->id, 'quantity' => 1, 'price' => 26000],
            ],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1000000],
        ])->assertOk();
        $this->assertTrue((bool) $edited->json('needsReview'));
        $this->assertStringContainsString('Fresh pork', $edited->json('reviewReason'));
    }
}
