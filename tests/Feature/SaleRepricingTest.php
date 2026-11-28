<?php

namespace Tests\Feature;

use App\Models\ProductPrice;
use App\Models\Sale;
use App\Models\SaleLine;

/**
 * The server decides the price. The browser may send the product price, the
 * warehouse's price-group price, or a live promotion price; anything else is
 * re-priced from the server and the sale waits for a manager's review, so a
 * stale or tampered browser can never choose what the shop charges.
 */
class SaleRepricingTest extends ApiTestCase
{
    private function price(int $price)
    {
        $beef = $this->product('MEAT-001');

        return $this->sell('MEAT-001', 1, ['items' => [
            ['productId' => $beef->id, 'quantity' => 1, 'price' => $price],
        ]]);
    }

    public function test_a_tampered_price_is_replaced_by_the_server_price(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister();

        $sale = $this->price(100)->assertCreated();

        $this->assertSame(32000, (int) $sale->json('grandTotal'));
        $this->assertSame(32000, (int) $sale->json('items.0.price'));
        $this->assertTrue($sale->json('needsReview'));
        $this->assertStringContainsString('price 32000', $sale->json('reviewReason'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'price_or_stock_warning',
            'entity_id' => $sale->json('id'),
        ]);
    }

    public function test_the_warehouse_group_price_wins_over_the_product_price(): void
    {
        $this->actingAsUser('admin021');
        ProductPrice::create(['product_id' => $this->product('MEAT-001')->id, 'price_group' => 'Wholesale', 'price' => 45000]);
        $this->warehouse('CEN')->update(['price_group' => 'Wholesale']);
        $this->openRegister();

        $this->price(45000)->assertCreated()->assertJsonPath('needsReview', false);

        $snapped = $this->price(32000)->assertCreated();
        $this->assertSame(45000, (int) $snapped->json('items.0.price'));
        $this->assertTrue($snapped->json('needsReview'));
    }

    public function test_a_live_promotion_price_is_accepted_and_is_the_target(): void
    {
        $this->actingAsUser('admin021');
        $this->product('MEAT-001')->update([
            'promo_price' => 30000,
            'promo_start' => now()->subDay()->toDateString(),
            'promo_end' => now()->addDay()->toDateString(),
        ]);
        $this->openRegister();

        $this->price(30000)->assertCreated()->assertJsonPath('needsReview', false);

        $snapped = $this->price(20000)->assertCreated();
        $this->assertSame(30000, (int) $snapped->json('items.0.price'));
        $this->assertTrue($snapped->json('needsReview'));
    }

    public function test_editing_an_old_sale_keeps_its_recorded_price(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister();
        $sale = $this->price(32000)->assertCreated();
        $beef = $this->product('MEAT-001');
        $beef->update(['price' => 40000]);

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$sale->json('id')}", [
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 40000],
            'note' => 'corrected note',
        ])->assertOk()->assertJsonPath('note', 'corrected note');

        $id = $sale->json('id');
        // The old price is not silently updated to today's product price.
        $this->assertSame(32000, (int) SaleLine::where('document_id', $id)->value('price'));
        $this->assertFalse((bool) Sale::find($id)->needs_review);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'price_or_stock_warning', 'entity_id' => $id]);
    }

    public function test_change_due_is_recorded_for_cash_overpayment(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister();

        $sale = $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $this->product('MEAT-001')->id, 'quantity' => 1, 'price' => 32000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 100000],
        ])->assertCreated();

        $this->assertSame(32000, (int) $sale->json('paid'));
        $this->assertSame(68000, (int) $sale->json('changeDue'));
        $this->assertSame('paid', $sale->json('paymentStatus'));
    }
}