<?php

namespace Tests\Feature;

use App\Models\Sale;

/**
 * The browser and the server must agree on what a refund pays back: the
 * sale's order discount and tax follow the returned value, and a decimal
 * (a percentage of 12,345) must not fail the whole sync.
 */
class SaleReturnAmountTest extends ApiTestCase
{
    public function test_returning_a_discounted_sale_refunds_the_paid_amount(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $gross = 5 * $beef->price;
        $discount = (int) round($gross / 10); // 10% off the order

        $sale = $this->sell('MEAT-001', 5, ['discount' => $discount])->assertCreated();
        $paid = $gross - $discount;

        // Returning everything used to ask for the gross value (422 here).
        $return = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'refundMethod' => 'Cash',
            'items' => [[
                'productId' => $beef->id,
                'quantity' => 5,
                'price' => $beef->price,
            ]],
        ])->assertCreated();

        $return->assertJsonPath('total', $gross)
            ->assertJsonPath('discount', $discount)
            ->assertJsonPath('grandTotal', $paid)
            ->assertJsonPath('paid', $paid);

        // `returned` is money given back, so the sale keeps the same balance.
        $this->assertSame($paid, (int) Sale::find($sale->json('id'))->returned);
        $this->assertSame(0, (int) Sale::find($sale->json('id'))->paid - (int) Sale::find($sale->json('id'))->returned);
    }

    public function test_returning_everything_gives_back_the_rounded_cash_paid(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');

        // 1.01 kg = 32,320 ៛; the till charges up to the 100 ៛ note (32,400).
        $sale = $this->sell('MEAT-001', 1.01)->assertCreated();
        $this->assertSame(32400, $sale->json('grandTotal'));

        $return = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id,
                'quantity' => 1.01,
                'price' => $beef->price,
            ]],
        ])->assertCreated();

        // A full return gives back what the customer paid, rounding included.
        $return->assertJsonPath('grandTotal', 32400)->assertJsonPath('paid', 32400);
        $this->assertSame(32400, (int) Sale::find($sale->json('id'))->returned);
    }

    public function test_a_partial_return_still_refunds_only_its_share(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');

        $sale = $this->sell('MEAT-001', 1.01)->assertCreated();

        $return = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id,
                'quantity' => 0.5,
                'price' => $beef->price,
            ]],
        ])->assertCreated();

        $return->assertJsonPath('grandTotal', 16000);
    }

    public function test_a_decimal_percentage_from_the_browser_is_rounded_not_rejected(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');

        // 12,345 × 10% = 1,234.5 arrives as a decimal.
        $sale = $this->sell('MEAT-001', 1, [
            'order_tax' => 1234.5,
            'discount' => 500.5,
            'shipping' => 250.25,
            'payment' => ['method' => 'Cash', 'tendered_riel' => 1000000],
            'payments' => [['method' => 'Cash', 'amount' => 1000.4]],
        ])->assertCreated();

        $this->assertSame(1235, $sale->json('orderTax'));
        $this->assertSame(501, $sale->json('discount'));
        $this->assertSame(250, $sale->json('shipping'));
        $this->assertSame(1000, $sale->json('paid'));
        // The cost is snapshotted on the line for the reports, but a cashier
        // (no products.cost) does not receive it in the response.
        $this->assertArrayNotHasKey('cost', $sale->json('items.0'));
        $this->assertGreaterThan(0, (int) \App\Models\SaleLine::where('document_id', $sale->json('id'))->value('cost'));
    }
}
