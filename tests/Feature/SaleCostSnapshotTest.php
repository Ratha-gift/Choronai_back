<?php

namespace Tests\Feature;

use App\Models\SaleLine;

/**
 * The browser often has no cost (a cashier cannot see `products.cost`), and
 * lines written before the snapshot existed carry 0. Either way the server
 * must save the product's cost, not a zero that turns profit into revenue.
 * Cashiers do not receive the cost back, exactly like the product catalog.
 */
class SaleCostSnapshotTest extends ApiTestCase
{
    public function test_a_sale_without_a_cost_saves_the_product_cost(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->product('MEAT-001')->update(['cost' => 4321]);

        $sale = $this->sell('MEAT-001', 2)->assertCreated();

        $this->assertArrayNotHasKey('cost', $sale->json('items.0'));
        $this->assertSame(4321, (int) SaleLine::where('document_id', $sale->json('id'))->value('cost'));
    }

    public function test_a_zero_cost_from_the_browser_does_not_hide_the_product_cost(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $product = $this->product('MEAT-001');
        $product->update(['cost' => 4321]);

        $sale = $this->postJson('/api/v1/sales', [
            'items' => [[
                'productId' => $product->id,
                'quantity' => 1,
                'price' => $product->price,
                'cost' => 0,
            ]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1000000],
        ])->assertCreated();

        $this->assertSame(4321, (int) SaleLine::where('document_id', $sale->json('id'))->value('cost'));
    }

    public function test_an_owner_sees_the_saved_cost_in_the_response(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $this->product('MEAT-001')->update(['cost' => 4321]);

        $sale = $this->sell('MEAT-001', 1)->assertCreated();

        $this->assertSame(4321, $sale->json('items.0.cost'));
    }
}