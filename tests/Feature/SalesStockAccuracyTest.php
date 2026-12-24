<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Support\Str;

/** Regression tests for sale history, customer, payment, note and oversell fixes. */
class SalesStockAccuracyTest extends ApiTestCase
{
    private function combo(array $parts): string
    {
        $this->actingAsUser('admin021');
        $id = $this->postJson('/api/v1/products', [
            'sku' => 'COMBO-ACC', 'name' => 'Accuracy combo', 'type' => 'combo', 'price' => 50000,
            'comboItems' => array_map(fn ($part) => [
                'productId' => $this->product($part[0])->id, 'quantity' => $part[1],
            ], $parts),
        ])->assertCreated()->json('id');
        $this->actingAsUser('cashier01');

        return $id;
    }

    private function editCombo(string $id, string $sku, float $quantity): void
    {
        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/products/{$id}", [
            'comboItems' => [['productId' => $this->product($sku)->id, 'quantity' => $quantity]],
        ])->assertOk();
    }

    private function commitSaleChange(array $snapshot, string $saleId, callable $change): array
    {
        $rows = collect($snapshot['data']['choronai-sales-v1'])
            ->map(fn ($row) => $row['id'] === $saleId ? $change($row) : $row)
            ->values()->all();

        return $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => $rows, 'remove' => []]]],
        ])->assertOk()->json();
    }

    public function test_editing_or_returning_an_old_combo_sale_uses_the_composition_sold(): void
    {
        $combo = $this->combo([['MEAT-001', 1], ['MEAT-002', 0.5]]);
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 100000, 'round' => false],
        ])->assertCreated();
        $id = $sale->json('id');
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(29.0, $this->stock('MEAT-002', 'CEN'));

        // The shop changes the combo recipe, then fixes a note on the old sale.
        $this->editCombo($combo, 'FISH-001', 1);
        $this->putJson("/api/v1/sales/{$id}", [
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 100000, 'round' => false],
            'note' => 'Corrected note',
        ])->assertOk();

        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(29.0, $this->stock('MEAT-002', 'CEN'));
        $this->assertSame(30.0, $this->stock('FISH-001', 'CEN'));
        $this->assertSame('Corrected note', Sale::find($id)->note);

        // A full return puts back the beef/pork it took, never the new recipe.
        $this->actingAsUser('cashier01');
        $this->postJson('/api/v1/sale-returns', [
            'saleId' => $id,
            'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $combo, 'quantity' => 2, 'price' => 50000]],
        ])->assertCreated();

        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(30.0, $this->stock('MEAT-002', 'CEN'));
        $this->assertSame(30.0, $this->stock('FISH-001', 'CEN'));
    }

    public function test_workspace_customer_change_uses_the_name_even_with_a_stale_id(): void
    {
        $dara = Customer::where('name', 'Sok Dara')->firstOrFail();
        $sophea = Customer::where('name', 'Chan Sophea')->firstOrFail();
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $id = $this->sell('MEAT-001', 1, [
            'customerId' => $dara->id,
            'memberCardNo' => '00002',
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 32000, 'round' => false],
        ])->assertCreated()->json('id');
        $this->assertDatabaseHas('sales', ['id' => $id, 'customer_id' => $dara->id]);

        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $row = collect($snapshot['data']['choronai-sales-v1'])->firstWhere('id', $id);
        $this->assertSame('Sok Dara', $row['customer']);
        // The old browser kept customerId/memberCard from the previous customer.
        $this->commitSaleChange($snapshot, $id, fn ($old) => [
            ...$old, 'customer' => 'Chan Sophea',
        ]);

        $sale = Sale::find($id);
        $this->assertSame($sophea->id, $sale->customer_id);
        $this->assertNull($sale->member_card_id);
    }

    public function test_note_only_workspace_edit_is_saved(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $id = $this->sell('MEAT-001', 1, ['note' => 'Original note'])->assertCreated()->json('id');
        $paymentId = Payment::where('sale_id', $id)->value('id');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $this->commitSaleChange($snapshot, $id, fn ($old) => [
            ...$old, 'note' => 'Changed note',
        ]);

        $this->assertSame('Changed note', Sale::find($id)->note);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame([$paymentId], Payment::where('sale_id', $id)->pluck('id')->all());
    }

    public function test_editing_a_sale_keeps_later_payment_metadata(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0],
        ])->assertCreated();
        $id = $sale->json('id');
        $this->postJson("/api/v1/sales/{$id}/payments", [
            'method' => 'Cash', 'amount' => (int) $sale->json('grandTotal'),
            'note' => 'paid later', 'paid_at' => '2026-12-01T09:30:00Z',
        ])->assertOk();
        $payment = Payment::where('sale_id', $id)->firstOrFail();

        $newTotal = 2 * $beef->price;
        $this->putJson("/api/v1/sales/{$id}", [
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => $beef->price]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => $newTotal, 'round' => false],
        ])->assertOk()->assertJsonPath('paid', $newTotal);

        $kept = Payment::findOrFail($payment->id);
        $this->assertSame($id, $kept->sale_id);
        $this->assertSame($newTotal, (int) $kept->amount);
        $this->assertSame('Cash', $kept->method);
        $this->assertSame('paid later', $kept->note);
        $this->assertSame('2026-12-01 09:30', $kept->paid_at->format('Y-m-d H:i'));
        $this->assertSame($payment->created_by, $kept->created_by);
        $this->assertSame(1, Payment::where('sale_id', $id)->count());

        // Correcting the method in the same edit also keeps the same row.
        $this->putJson("/api/v1/sales/{$id}", [
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => $beef->price]],
            'payment' => ['method' => 'ABA / KHQR', 'tenderedRiel' => $newTotal, 'round' => false],
        ])->assertOk();

        $corrected = Payment::findOrFail($payment->id);
        $this->assertSame('ABA / KHQR', $corrected->method);
        $this->assertSame('paid later', $corrected->note);
        $this->assertSame('2026-12-01 09:30', $corrected->paid_at->format('Y-m-d H:i'));
        $this->assertSame(1, Payment::where('sale_id', $id)->count());
    }

    public function test_overselling_then_receiving_leaves_no_phantom_batches(): void
    {
        $warehouse = Warehouse::create([
            'code' => 'TST', 'name' => 'Test warehouse', 'type' => 'branch',
            'branch_id' => Branch::firstOrFail()->id,
        ]);
        $beef = $this->product('MEAT-001');
        $stock = app(StockService::class);

        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $warehouse->id,
            [['product_id' => $beef->id, 'quantity' => 10, 'expiry' => '2027-01-31']]);
        $stock->apply('sale', (string) Str::uuid(), 'sale', $warehouse->id,
            [['product_id' => $beef->id, 'quantity' => -15]], true);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $warehouse->id,
            [['product_id' => $beef->id, 'quantity' => 20, 'expiry' => '2027-06-30']]);
        $stock->apply('sale', (string) Str::uuid(), 'sale', $warehouse->id,
            [['product_id' => $beef->id, 'quantity' => -15]], true);

        $this->assertSame([], $stock->remainingLots($beef->id, $warehouse->id));
        $this->assertSame(0.0, (float) StockLevel::where([
            'product_id' => $beef->id, 'warehouse_id' => $warehouse->id,
        ])->value('quantity'));
    }
}
