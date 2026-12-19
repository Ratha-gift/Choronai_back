<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SaleReturn;
use Illuminate\Support\Str;

class RegisterSummaryTest extends ApiTestCase
{
    public function test_summary_matches_sql_aggregate_for_split_credit_legacy_and_refunds(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $register = $this->openRegister(cash: 10000);
        $warehouse = $this->warehouse('CEN');

        $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
            'discount' => 4000,
            'payment' => ['method' => 'Mixed', 'tendered_riel' => 60000, 'round' => false],
            'payments' => [
                ['method' => 'Cash', 'amount' => 24000],
                ['method' => 'ABA / KHQR', 'amount' => 36000],
            ],
        ])->assertCreated();

        $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'discount' => 2000,
            'payment' => ['method' => 'Not yet paid', 'round' => false],
        ])->assertCreated();

        // An older sale with no payment rows and an older refund with no register.
        Sale::create([
            'reference' => 'LEGACY/'.Str::upper(Str::random(6)),
            'date' => now(),
            'warehouse_id' => $warehouse->id,
            'register_id' => $register,
            'total' => 8500,
            'order_tax' => 0,
            'discount' => 500,
            'shipping' => 0,
            'grand_total' => 8000,
            'paid' => 5000,
            'payment_status' => 'partial',
            'status' => 'completed',
            'payment_method' => 'Cash',
            'created_by' => auth()->id(),
        ]);
        SaleReturn::create([
            'reference' => 'RET-LEGACY/'.Str::upper(Str::random(6)),
            'date' => now(),
            'warehouse_id' => $warehouse->id,
            'register_id' => null,
            'total' => 1500,
            'order_tax' => 0,
            'discount' => 0,
            'shipping' => 0,
            'grand_total' => 1500,
            'paid' => 1500,
            'payment_status' => 'paid',
            'status' => 'completed',
            'refund_method' => 'Cash',
            'created_by' => auth()->id(),
        ]);
        SaleReturn::create([
            'reference' => 'RET/'.Str::upper(Str::random(6)),
            'date' => now(),
            'warehouse_id' => $warehouse->id,
            'register_id' => $register,
            'total' => 700,
            'order_tax' => 0,
            'discount' => 0,
            'shipping' => 0,
            'grand_total' => 700,
            'paid' => 500,
            'payment_status' => 'partial',
            'status' => 'completed',
            'refund_method' => 'Cash',
            'created_by' => auth()->id(),
        ]);

        $this->getJson("/api/v1/registers/{$register}/summary")
            ->assertOk()
            ->assertJson([
                'byMethod' => ['cash' => 29000, 'ABA / KHQR' => 36000, 'card' => 0, 'Bank transfer' => 0],
                'notPaid' => 33000,
                'discounts' => 6500,
                'totalSales' => 98000,
                'refunds' => 2200,
                'cashRefunds' => 2000,
                'expectedCash' => 37000,
                'invoices' => 3,
            ]);
    }
}
