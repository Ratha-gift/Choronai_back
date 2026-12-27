<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\StockMovement;
use App\Services\StockService;
use Illuminate\Support\Str;

/**
 * Sales take the batch that expires first (FEFO), the ledger records which
 * batch every movement used, and a refund puts the goods back on the same
 * batches. Batches are derived from movements, never stored separately.
 */
class ExpiryFefoTest extends ApiTestCase
{
    private function receive(string $warehouse, string $sku, float $quantity, ?string $expiry): void
    {
        app(StockService::class)->apply('stock_document', (string) Str::uuid(), 'receive',
            $this->warehouse($warehouse)->id, [[
                'product_id' => $this->product($sku)->id, 'quantity' => $quantity, 'expiry' => $expiry,
            ]]);
    }

    private function lots(string $warehouse, string $sku): array
    {
        return app(StockService::class)->remainingLots(
            $this->product($sku)->id, $this->warehouse($warehouse)->id,
        );
    }

    private function combo(): string
    {
        $this->actingAsUser('admin021');
        $id = $this->postJson('/api/v1/products', [
            'sku' => 'COMBO-EXP', 'name' => 'Expiry BBQ pack', 'type' => 'combo', 'price' => 50000,
            'comboItems' => [
                ['productId' => $this->product('MEAT-001')->id, 'quantity' => 1],
                ['productId' => $this->product('MEAT-002')->id, 'quantity' => 0.5],
            ],
        ])->assertCreated()->json('id');
        $this->actingAsUser('cashier01');

        return $id;
    }

    public function test_a_sale_takes_the_earliest_expiry_first(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');

        $sale = $this->sell('MEAT-001', 15)->assertCreated();

        $this->assertEquals([
            ['expiry' => '2027-01-31', 'quantity' => 10],
            ['expiry' => '2027-06-30', 'quantity' => 5],
        ], $sale->json('items.0.expiries'));
        // 30 opened + 20 received − 15 sold.
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(2, StockMovement::where([
            'document_type' => 'sale', 'document_id' => $sale->json('id'),
        ])->count());
        // The undated opening stock is untouched: dated stock leaves first.
        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(5.0, $lots['2027-06-30']);
        $this->assertSame(30.0, $lots['']);
    }

    public function test_a_refund_puts_the_goods_back_on_the_same_batches(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $sale = $this->sell('MEAT-001', 15)->assertCreated();
        $beef = $this->product('MEAT-001');

        $return = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 15, 'price' => $beef->price]],
        ])->assertCreated();

        $this->assertEquals([
            ['expiry' => '2027-01-31', 'quantity' => 10],
            ['expiry' => '2027-06-30', 'quantity' => 5],
        ], $return->json('items.0.expiries'));
        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(10.0, $lots['2027-06-30']);
    }

    public function test_a_combo_sale_and_return_restore_the_same_expiry_batches(): void
    {
        $combo = $this->combo();
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $this->receive('CEN', 'MEAT-002', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-002', 10, '2027-06-30');
        $beef = $this->product('MEAT-001');
        $pork = $this->product('MEAT-002');

        $sale = $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 100000],
        ])->assertCreated();

        $this->assertEquals([
            ['productId' => $beef->id, 'expiry' => '2027-01-31', 'quantity' => 2],
            ['productId' => $pork->id, 'expiry' => '2027-01-31', 'quantity' => 1],
        ], $sale->json('items.0.expiries'));
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $porkLots = $this->lots('CEN', 'MEAT-002');
        $this->assertSame(8.0, $beefLots['2027-01-31']);
        $this->assertSame(10.0, $beefLots['2027-06-30']);
        $this->assertSame(30.0, $beefLots['']);
        $this->assertSame(9.0, $porkLots['2027-01-31']);
        $this->assertSame(10.0, $porkLots['2027-06-30']);
        $this->assertSame(30.0, $porkLots['']);

        $return = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
        ])->assertCreated();

        $this->assertEquals([
            ['productId' => $beef->id, 'expiry' => '2027-01-31', 'quantity' => 2],
            ['productId' => $pork->id, 'expiry' => '2027-01-31', 'quantity' => 1],
        ], $return->json('items.0.expiries'));
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $porkLots = $this->lots('CEN', 'MEAT-002');
        $this->assertSame(10.0, $beefLots['2027-01-31']);
        $this->assertSame(10.0, $beefLots['2027-06-30']);
        $this->assertSame(30.0, $beefLots['']);
        $this->assertSame(10.0, $porkLots['2027-01-31']);
        $this->assertSame(10.0, $porkLots['2027-06-30']);
        $this->assertSame(30.0, $porkLots['']);
        $this->assertSame(50.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(50.0, $this->stock('MEAT-002', 'CEN'));
    }

    public function test_combo_partial_returns_restore_each_batch_once(): void
    {
        $combo = $this->combo();
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $this->receive('CEN', 'MEAT-002', 20, '2027-01-31');

        $sale = $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $combo, 'quantity' => 15, 'price' => 50000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1000000],
        ])->assertCreated();
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $porkLots = $this->lots('CEN', 'MEAT-002');
        $this->assertArrayNotHasKey('2027-01-31', $beefLots);
        $this->assertSame(5.0, $beefLots['2027-06-30']);
        $this->assertSame(12.5, $porkLots['2027-01-31']);

        $first = $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $combo, 'quantity' => 10, 'price' => 50000]],
        ])->assertCreated();
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $porkLots = $this->lots('CEN', 'MEAT-002');
        $this->assertSame(10.0, $beefLots['2027-01-31']);
        $this->assertSame(5.0, $beefLots['2027-06-30']);
        $this->assertSame(17.5, $porkLots['2027-01-31']);

        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $combo, 'quantity' => 5, 'price' => 50000]],
        ])->assertCreated();
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $porkLots = $this->lots('CEN', 'MEAT-002');
        $this->assertSame(10.0, $beefLots['2027-01-31']);
        $this->assertSame(10.0, $beefLots['2027-06-30']);
        $this->assertSame(30.0, $beefLots['']);
        $this->assertSame(20.0, $porkLots['2027-01-31']);
        $this->assertSame(30.0, $porkLots['']);
    }

    public function test_a_combo_return_restores_only_the_batch_its_own_line_used(): void
    {
        $combo = $this->combo();
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 1, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $this->receive('CEN', 'MEAT-002', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $sale = $this->postJson('/api/v1/sales', [
            'items' => [
                ['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price],
                ['productId' => $combo, 'quantity' => 2, 'price' => 50000],
            ],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1000000],
        ])->assertCreated();
        // Direct beef takes the 1 kg January batch; the combo takes June beef.
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $this->assertArrayNotHasKey('2027-01-31', $beefLots);
        $this->assertSame(8.0, $beefLots['2027-06-30']);

        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
        ])->assertCreated();
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $this->assertArrayNotHasKey('2027-01-31', $beefLots);
        $this->assertSame(10.0, $beefLots['2027-06-30']);
        $this->assertSame(10.0, $this->lots('CEN', 'MEAT-002')['2027-01-31']);

        // Returning the direct line brings back the January batch it used.
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $sale->json('id'),
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated();
        $beefLots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(1.0, $beefLots['2027-01-31']);
        $this->assertSame(10.0, $beefLots['2027-06-30']);
    }

    public function test_deleting_a_sale_restores_the_batches(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $sale = $this->sell('MEAT-001', 15)->assertCreated();

        $this->actingAsUser('admin021');
        $this->deleteJson("/api/v1/sales/{$sale->json('id')}")->assertNoContent();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(10.0, $lots['2027-06-30']);
        $this->assertSame(50.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_stock_without_an_expiry_leaves_after_dated_batches(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-03-31');

        // An older deduction that never recorded a batch follows FEFO too.
        app(StockService::class)->apply('sale', (string) Str::uuid(), 'sale',
            $this->warehouse('CEN')->id, [['product_id' => $this->product('MEAT-001')->id, 'quantity' => -4]]);

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(6.0, $lots['2027-03-31']);
        $this->assertSame(30.0, $lots['']);
    }

    public function test_product_detail_lists_each_batch(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');

        $lots = $this->getJson('/api/v1/products/'.$this->product('MEAT-001')->id
            .'/stock-lots?warehouse_id='.$this->warehouse('CEN')->id)
            ->assertOk()->json('lots');

        $this->assertCount(3, $lots);
        $this->assertSame('2027-01-31', $lots[0]['expiry']);
        $this->assertSame(10, $lots[0]['quantity']);
        $this->assertGreaterThan(0, $lots[0]['daysLeft']);
        $this->assertSame('2027-06-30', $lots[1]['expiry']);
        $this->assertNull($lots[2]['expiry']);
        $this->assertNull($lots[2]['daysLeft']);
    }

    public function test_sale_edit_reallocates_from_the_current_batches(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $sale = $this->sell('MEAT-001', 15)->assertCreated();
        $beef = $this->product('MEAT-001');

        // The correction sells 12 instead of 15: it still takes the shortest
        // expiry first.
        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$sale->json('id')}", [
            'items' => [['productId' => $beef->id, 'quantity' => 12, 'price' => $beef->price]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 12 * $beef->price],
        ])->assertOk();

        $line = Sale::findOrFail($sale->json('id'))->lines()->firstOrFail();
        $this->assertEquals([
            ['expiry' => '2027-01-31', 'quantity' => 10],
            ['expiry' => '2027-06-30', 'quantity' => 2],
        ], $line->expiries);
    }

    public function test_the_expiry_date_of_a_batch_can_be_corrected(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');

        $this->postJson('/api/v1/products/'.$this->product('MEAT-001')->id.'/stock-lots', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'expiry' => '2027-01-31',
            'newExpiry' => '2027-03-31',
        ])->assertOk()->assertJsonPath('moved', 10);

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertArrayNotHasKey('2027-01-31', $lots);
        $this->assertSame(10.0, $lots['2027-03-31']);
        $this->assertSame(10.0, $lots['2027-06-30']);
        // The total stock does not change: only the date moved.
        $this->assertSame(50.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(2, StockMovement::where('reason', StockService::EXPIRY_CORRECTION)->count());
    }

    public function test_undated_stock_can_be_given_an_expiry_without_touching_dated_batches(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        // 7 arrived without an expiry; the opening 30 is undated too.
        $this->receive('CEN', 'MEAT-001', 7, null);

        $this->postJson('/api/v1/products/'.$this->product('MEAT-001')->id.'/stock-lots', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'expiry' => null,
            'newExpiry' => '2027-02-28',
            'quantity' => 7,
        ])->assertOk()->assertJsonPath('moved', 7);

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(7.0, $lots['2027-02-28']);
        $this->assertSame(30.0, $lots['']);
    }

    public function test_an_adjustment_can_change_one_batch_at_a_time(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('CEN', 'MEAT-001', 10, '2027-06-30');
        $beef = $this->product('MEAT-001');

        // The same product twice, once per batch: allowed for adjustments.
        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [
                ['productId' => $beef->id, 'quantity' => 3, 'type' => 'subtraction', 'expiry' => '2027-01-31', 'description' => 'Damaged'],
                ['productId' => $beef->id, 'quantity' => 2, 'type' => 'subtraction', 'expiry' => '2027-06-30', 'description' => 'Damaged'],
            ],
        ])->assertCreated()
            // Current Stock is the batch's own quantity, not the product total.
            ->assertJsonPath('items.0.currentStock', 10)
            ->assertJsonPath('items.1.currentStock', 10)
            ->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertOk();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(7.0, $lots['2027-01-31']);
        $this->assertSame(8.0, $lots['2027-06-30']);
        // 30 undated + 20 received − 5 adjusted.
        $this->assertSame(45.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_an_adjustment_can_give_undated_stock_an_expiry_without_touching_dated_batches(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 0, 'type' => 'addition',
                'expiry' => '2027-02-28', 'expiryChanged' => true, 'previousExpiry' => null,
                'description' => 'Give expiry',
            ]],
        ])->assertCreated()
            ->assertJsonPath('items.0.currentStock', 30)
            ->assertJsonPath('items.0.expiry', '2027-02-28')
            ->assertJsonPath('items.0.expiryChanged', true)
            ->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertOk();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(30.0, $lots['2027-02-28']);
        $this->assertArrayNotHasKey('', $lots);
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_an_adjustment_can_move_a_dated_batch_to_another_expiry(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 0, 'type' => 'addition',
                'expiry' => '2027-03-31', 'expiryChanged' => true, 'previousExpiry' => '2027-01-31',
            ]],
        ])->assertCreated()->assertJsonPath('items.0.currentStock', 10)->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertOk();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertArrayNotHasKey('2027-01-31', $lots);
        $this->assertSame(10.0, $lots['2027-03-31']);
        $this->assertSame(30.0, $lots['']);
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_moving_an_expiry_can_also_count_more_or_less_stock(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 2, 'type' => 'addition',
                'expiry' => '2027-02-28', 'expiryChanged' => true, 'previousExpiry' => null,
            ]],
        ])->assertCreated()->assertJsonPath('items.0.currentStock', 30)->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertOk();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(32.0, $lots['2027-02-28']);
        $this->assertArrayNotHasKey('', $lots);
        $this->assertSame(42.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_subtracting_undated_stock_leaves_dated_batches_alone(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 4, 'type' => 'subtraction']],
        ])->assertCreated()->assertJsonPath('items.0.currentStock', 30)->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertOk();

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(26.0, $lots['']);
        $this->assertSame(36.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_an_adjustment_cannot_take_more_than_the_chosen_batch_has(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('CEN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/adjustments', [
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 15, 'type' => 'subtraction', 'expiry' => '2027-01-31',
            ]],
        ])->assertCreated()->assertJsonPath('items.0.currentStock', 10)->json('id');

        $this->postJson("/api/v1/stock/adjustments/{$id}/approve")->assertStatus(422);

        $lots = $this->lots('CEN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(30.0, $lots['']);
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_a_sale_of_expired_stock_is_flagged_for_review(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $expired = now()->subDay()->toDateString();
        $this->receive('CEN', 'MEAT-001', 5, $expired);

        $sale = $this->sell('MEAT-001', 2)->assertCreated();

        $record = Sale::findOrFail($sale->json('id'));
        $this->assertTrue($record->needs_review);
        $this->assertStringContainsString('Expired stock sold', $record->review_reason);
        $this->assertStringContainsString($expired, $record->review_reason);
    }

    public function test_a_write_off_removes_the_chosen_dated_batch_and_is_not_restored(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-06-30');
        $beef = $this->product('MEAT-001');
        $body = [
            'warehouseId' => $this->warehouse('MAIN')->id,
            'status' => 'pending',
            'items' => [[
                'productId' => $beef->id, 'quantity' => 4, 'price' => 25000,
                'expiry' => '2027-06-30', 'batchExact' => true,
            ]],
        ];

        $id = $this->postJson('/api/v1/stock/issues', $body)
            ->assertCreated()
            ->assertJsonPath('items.0.batchExact', true)
            ->assertJsonPath('items.0.expiry', '2027-06-30')
            ->assertJsonPath('items.0.currentStock', 10)
            ->json('id');
        $this->assertSame(90.0, $this->stock('MEAT-001', 'MAIN'));

        $this->postJson("/api/v1/stock/issues/{$id}/accept")->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame(86.0, $this->stock('MEAT-001', 'MAIN'));
        $lots = $this->lots('MAIN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(6.0, $lots['2027-06-30']);
        $this->assertSame(70.0, $lots['']);
        $movement = StockMovement::where([
            'document_type' => 'stock_document', 'document_id' => $id,
        ])->sole();
        $this->assertSame('issue_batch', $movement->reason);
        $this->assertSame('2027-06-30', $movement->expiry->format('Y-m-d'));
        $this->assertSame(-4.0, $movement->quantity);

        // The document stays as the record of what was thrown away: it cannot
        // be edited, deleted or rejected to put stock back.
        $this->putJson("/api/v1/stock/issues/{$id}", $body)->assertStatus(409);
        $this->deleteJson("/api/v1/stock/issues/{$id}")->assertStatus(409);
        $this->postJson("/api/v1/stock/issues/{$id}/reject")->assertStatus(409);
        $this->assertSame(86.0, $this->stock('MEAT-001', 'MAIN'));
        $this->getJson("/api/v1/stock/issues/{$id}")
            ->assertOk()
            ->assertJsonPath('items.0.expiry', '2027-06-30')
            ->assertJsonPath('items.0.batchExact', true);
    }

    public function test_a_write_off_can_remove_undated_stock_without_touching_dated_batches(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/issues', [
            'warehouseId' => $this->warehouse('MAIN')->id,
            'status' => 'pending',
            'items' => [[
                'productId' => $beef->id, 'quantity' => 5, 'price' => 25000,
                'expiry' => null, 'batchExact' => true,
            ]],
        ])->assertCreated()->assertJsonPath('items.0.currentStock', 70)->json('id');

        $this->postJson("/api/v1/stock/issues/{$id}/accept")->assertOk();

        $lots = $this->lots('MAIN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(65.0, $lots['']);
        $this->assertSame(75.0, $this->stock('MEAT-001', 'MAIN'));
        $movement = StockMovement::where([
            'document_type' => 'stock_document', 'document_id' => $id,
        ])->sole();
        $this->assertSame('issue_batch', $movement->reason);
        $this->assertNull($movement->expiry);
    }

    public function test_a_write_off_can_list_one_product_once_per_batch(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-01-31');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-06-30');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/issues', [
            'warehouseId' => $this->warehouse('MAIN')->id,
            'status' => 'pending',
            'items' => [
                ['productId' => $beef->id, 'quantity' => 3, 'price' => 25000,
                    'expiry' => '2027-01-31', 'batchExact' => true],
                ['productId' => $beef->id, 'quantity' => 4, 'price' => 25000,
                    'expiry' => null, 'batchExact' => true],
                ['productId' => $beef->id, 'quantity' => 2, 'price' => 25000,
                    'expiry' => '2027-06-30', 'batchExact' => true],
            ],
        ])->assertCreated()->assertJsonCount(3, 'items')
            ->assertJsonPath('items.0.currentStock', 10)
            ->assertJsonPath('items.1.currentStock', 70)
            ->assertJsonPath('items.2.currentStock', 10)
            ->json('id');

        $this->postJson("/api/v1/stock/issues/{$id}/accept")->assertOk();

        $lots = $this->lots('MAIN', 'MEAT-001');
        $this->assertSame(7.0, $lots['2027-01-31']);
        $this->assertSame(8.0, $lots['2027-06-30']);
        $this->assertSame(66.0, $lots['']);
        $this->assertSame(81.0, $this->stock('MEAT-001', 'MAIN'));
    }

    public function test_a_write_off_cannot_take_more_than_the_chosen_batch_has(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $id = $this->postJson('/api/v1/stock/issues', [
            'warehouseId' => $this->warehouse('MAIN')->id,
            'status' => 'pending',
            'items' => [[
                'productId' => $beef->id, 'quantity' => 11, 'price' => 25000,
                'expiry' => '2027-01-31', 'batchExact' => true,
            ]],
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/stock/issues/{$id}/accept")->assertStatus(422);

        $lots = $this->lots('MAIN', 'MEAT-001');
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(70.0, $lots['']);
        $this->assertSame(80.0, $this->stock('MEAT-001', 'MAIN'));
        $this->getJson("/api/v1/stock/issues/{$id}")->assertJsonPath('status', 'pending');
    }

    public function test_a_write_off_created_already_done_uses_the_chosen_batch(): void
    {
        $this->actingAsUser('admin021');
        $this->receive('MAIN', 'MEAT-001', 10, '2027-01-31');
        $beef = $this->product('MEAT-001');

        $this->postJson('/api/v1/stock/issues', [
            'warehouseId' => $this->warehouse('MAIN')->id,
            'items' => [[
                'productId' => $beef->id, 'quantity' => 4, 'price' => 25000,
                'expiry' => '2027-01-31', 'batchExact' => true,
            ]],
        ])->assertCreated()->assertJsonPath('status', 'completed');

        $lots = $this->lots('MAIN', 'MEAT-001');
        $this->assertSame(6.0, $lots['2027-01-31']);
        $this->assertSame(70.0, $lots['']);
        $this->assertSame(76.0, $this->stock('MEAT-001', 'MAIN'));
    }
}
