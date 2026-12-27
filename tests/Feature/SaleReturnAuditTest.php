<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\StockService;
use Illuminate\Support\Str;

/**
 * Sale returns: per-line restock, multi-return completion, unpaid sales,
 * cross-branch warehouse safety, expiry lots, attachment and refund method.
 */
class SaleReturnAuditTest extends ApiTestCase
{
    public function test_each_return_line_decides_whether_stock_comes_back(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->sell('MEAT-001', 2)->assertCreated();
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));

        // Spoiled goods: refunded, but not added back to stock.
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price, 'returnStock' => false,
            ]],
        ])->assertCreated()->assertJsonPath('items.0.returnStock', false);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('sale_return_lines', [
            'product_id' => $beef->id, 'quantity' => 1, 'return_stock' => 0,
        ]);

        // Good goods: the same return form can restock the next line.
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price, 'returnStock' => true,
            ]],
        ])->assertCreated()->assertJsonPath('items.0.returnStock', true);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_returning_the_last_product_completes_the_sale_and_returns_all_paid(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $fish = $this->product('FISH-001');
        $sale = $this->postJson('/api/v1/sales', [
            'items' => [
                ['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price],
                ['productId' => $fish->id, 'quantity' => 1, 'price' => $fish->price],
            ],
            // One riel makes the cash charge round up to the next 100 riel note.
            'shipping' => 1,
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1000000],
        ])->assertCreated();
        $paid = (int) $sale->json('paid');
        $this->assertGreaterThan($beef->price + $fish->price, $paid);

        $first = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated();
        $firstRefund = (int) $first->json('grandTotal');
        $this->assertSame($beef->price, $firstRefund);

        // The last product completes the return, even though the earlier
        // product is not in this request's lines.
        $second = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $fish->id, 'quantity' => 1, 'price' => $fish->price]],
        ])->assertCreated();
        $secondRefund = (int) $second->json('grandTotal');
        $this->assertSame($paid, $firstRefund + $secondRefund);
        $this->assertSame($paid, (int) Sale::findOrFail($sale->json('id'))->returned);
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(30.0, $this->stock('FISH-001', 'CEN'));
    }

    public function test_owner_cannot_restock_a_cross_branch_refund_in_the_wrong_warehouse(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $register = $this->openRegister('CEN');
        $id = $this->sell('MEAT-001', 2)->assertCreated()->json('id');
        $this->postJson("/api/v1/registers/{$register}/close", ['countedRiel' => 0])->assertOk();
        $this->openRegister('MAIN');

        // The sale was made at Central; sending Main in the body must be refused.
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id, 'warehouseId' => $this->warehouse('MAIN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertStatus(422);
        $this->assertSame(0, SaleReturn::where('sale_id', $id)->count());
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(70.0, $this->stock('MEAT-001', 'MAIN'));

        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id, 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated();
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(70.0, $this->stock('MEAT-001', 'MAIN'));
    }

    public function test_an_unpaid_sale_must_be_paid_before_goods_can_be_returned(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0],
        ])->assertCreated();
        $id = $sale->json('id');
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));

        // A credit sale owes money: no cash may be paid out and the debt must
        // not silently disappear.
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id, 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 0.5, 'price' => $beef->price]],
        ])->assertStatus(422);
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id, 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertStatus(422);
        $this->assertSame(0, SaleReturn::where('sale_id', $id)->count());
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));

        // Once the invoice is paid in full, returning it works normally.
        $this->postJson("/api/v1/sales/{$id}/payments", [
            'method' => 'Cash', 'amount' => $sale->json('grandTotal'),
        ])->assertOk();
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id, 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated()->assertJsonPath('grandTotal', $sale->json('grandTotal'));
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_multiple_partial_returns_restore_each_expiry_batch_once(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $stock = app(StockService::class);
        $cen = $this->warehouse('CEN')->id;
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $cen, [[
            'product_id' => $beef->id, 'quantity' => 10, 'expiry' => '2027-01-31',
        ]]);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $cen, [[
            'product_id' => $beef->id, 'quantity' => 10, 'expiry' => '2027-06-30',
        ]]);
        $sale = $this->sell('MEAT-001', 15)->assertCreated();

        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $cen,
            'items' => [['productId' => $beef->id, 'quantity' => 5, 'price' => $beef->price]],
        ])->assertCreated();
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'), 'warehouseId' => $cen,
            'items' => [['productId' => $beef->id, 'quantity' => 10, 'price' => $beef->price]],
        ])->assertCreated();

        $lots = $stock->remainingLots($beef->id, $cen);
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(10.0, $lots['2027-06-30']);
        $this->assertSame(30.0, $lots['']);
    }

    public function test_workspace_return_keeps_per_line_restock_refund_method_and_attachment(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->sell('MEAT-001', 1)->assertCreated();
        $before = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $clientReturn = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before['revision'], 'patch' => true,
            'ops' => ['choronai-saleReturns-v1' => ['rows' => ['upsert' => [[
                'id' => $clientReturn, 'reference' => 'RET/TEST/ATTACH',
                'referenceTo' => $sale->json('reference'), 'date' => now()->toIso8601String(),
                'warehouse' => $this->warehouse('CEN')->name,
                'items' => [[
                    'productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price, 'returnStock' => false,
                ]],
                'grandTotal' => $beef->price, 'paid' => $beef->price,
                'refundMethod' => 'ABA / KHQR', 'document' => 'return-slip.pdf',
            ]], 'remove' => []]]],
        ])->assertOk();

        $stored = SaleReturn::where('sale_id', $sale->json('id'))->firstOrFail();
        $this->assertSame('ABA / KHQR', $stored->refund_method);
        $this->assertSame('return-slip.pdf', $stored->attachment);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('sale_return_lines', [
            'document_id' => $stored->id, 'product_id' => $beef->id, 'return_stock' => 0,
        ]);

        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $row = collect($snapshot['choronai-saleReturns-v1'])->firstWhere('id', $stored->id);
        $this->assertSame('return-slip.pdf', $row['document']);
        $this->assertSame('ABA / KHQR', $row['refundMethod']);
        $this->assertFalse($row['items'][0]['returnStock']);
    }
}
