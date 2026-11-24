<?php

namespace Tests\Feature;

use App\Models\ProductPrice;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Str;

class PriceGroupTest extends ApiTestCase
{
    public function test_product_prices_per_group_are_saved_and_returned(): void
    {
        $this->actingAsUser('admin021');
        $created = $this->postJson('/api/v1/products', [
            'id' => (string) Str::uuid(),
            'sku' => 'MEAT-009',
            'name' => 'Group beef',
            'category' => 'Meat',
            'price' => 60000,
            'prices' => [['group' => 'Wholesale', 'price' => 55000]],
        ])->assertCreated();

        $created->assertJsonPath('price', 60000)
            ->assertJsonPath('prices.0.group', 'Wholesale')
            ->assertJsonPath('prices.0.price', 55000);
        $id = $created->json('id');
        $this->assertDatabaseHas('product_prices', ['product_id' => $id, 'price_group' => 'Wholesale', 'price' => 55000]);

        $this->patchJson("/api/v1/products/{$id}", ['prices' => [['group' => 'Wholesale', 'price' => 50000]]])
            ->assertOk()->assertJsonPath('prices.0.price', 50000);
        $this->assertDatabaseHas('product_prices', ['product_id' => $id, 'price_group' => 'Wholesale', 'price' => 50000]);
        $this->assertDatabaseHas('price_changes', ['product_id' => $id, 'old_price' => 55000, 'new_price' => 50000]);
    }

    public function test_pos_catalog_uses_the_warehouse_price_group(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        ProductPrice::create(['product_id' => $beef->id, 'price_group' => 'Wholesale', 'price' => 45000]);
        $this->warehouse('CEN')->update(['price_group' => 'Wholesale']);

        // The Central shop sells at its group price; the main warehouse keeps
        // the product price. Both read and write the same product and sales.
        $central = $this->getJson('/api/v1/products?warehouseId='.$this->warehouse('CEN')->id.'&search=MEAT-001')
            ->assertOk()->json('rows.0');
        $this->assertSame(45000, $central['price']);
        $this->assertSame('Wholesale', $central['prices'][0]['group']);

        $main = $this->getJson('/api/v1/products?warehouseId='.$this->warehouse('MAIN')->id.'&search=MEAT-001')
            ->assertOk()->json('rows.0');
        $this->assertSame(32000, $main['price']);
    }

    public function test_a_sale_is_checked_against_its_warehouse_price_group(): void
    {
        $this->actingAsUser('admin021');
        ProductPrice::create(['product_id' => $this->product('MEAT-001')->id, 'price_group' => 'Wholesale', 'price' => 45000]);
        $this->warehouse('CEN')->update(['price_group' => 'Wholesale']);
        $this->openRegister();

        $this->sell('MEAT-001', 1, ['items' => [[
            'productId' => $this->product('MEAT-001')->id, 'quantity' => 1, 'price' => 32000,
        ]]])->assertCreated();

        // The line was priced at the product price, not at Central's group price.
        $audit = \DB::table('audit_logs')->where('action', 'price_or_stock_warning')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('price 45000', $audit->after);
    }

    public function test_changing_group_prices_needs_the_product_price_permission(): void
    {
        $group = UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => ['products.view', 'products.edit']]);
        User::where('username', 'cashier01')->update(['group_id' => $group->id]);
        $this->actingAsUser('cashier01');

        $beef = $this->product('MEAT-001');
        $this->patchJson("/api/v1/products/{$beef->id}", ['prices' => [['group' => 'Wholesale', 'price' => 1000]]])
            ->assertForbidden();
        $this->assertDatabaseMissing('product_prices', ['product_id' => $beef->id, 'price_group' => 'Wholesale']);
    }
}
