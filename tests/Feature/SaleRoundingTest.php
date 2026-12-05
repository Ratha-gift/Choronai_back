<?php

namespace Tests\Feature;

use App\Models\Sale;

class SaleRoundingTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsUser('cashier01');
    }

    public function test_the_charge_rounds_up_and_the_change_rounds_down(): void
    {
        $this->openRegister();
        $sale = $this->sell('FISH-001', 1, [
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 13660],
        ])->assertCreated()
            ->assertJsonPath('totalBeforeRounding', 12340)
            ->assertJsonPath('rounding', 60)
            ->assertJsonPath('grandTotal', 12400)
            ->assertJsonPath('paid', 12400)
            ->assertJsonPath('changeBeforeRounding', 1260)
            ->assertJsonPath('changeDue', 1200)
            ->assertJsonPath('paymentStatus', 'paid');

        $this->assertDatabaseHas('sales', [
            'id' => $sale->json('id'),
            'total_before_rounding' => 12340,
            'rounding' => 60,
            'grand_total' => 12400,
            'change_before_rounding' => 1260,
            'change_due' => 1200,
        ]);
    }

    public function test_a_charge_already_on_the_note_is_unchanged(): void
    {
        $this->openRegister();
        $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 32000],
        ])->assertCreated()
            ->assertJsonPath('totalBeforeRounding', 32000)
            ->assertJsonPath('rounding', 0)
            ->assertJsonPath('grandTotal', 32000)
            ->assertJsonPath('paid', 32000)
            ->assertJsonPath('changeBeforeRounding', 0)
            ->assertJsonPath('changeDue', 0);
    }

    public function test_a_change_already_on_the_note_is_unchanged(): void
    {
        $this->openRegister();
        $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 34000],
        ])->assertCreated()
            ->assertJsonPath('grandTotal', 32000)
            ->assertJsonPath('changeBeforeRounding', 2000)
            ->assertJsonPath('changeDue', 2000);
    }

    public function test_a_credit_sale_has_no_change(): void
    {
        $this->openRegister();
        $this->sell('FISH-001', 1, [
            'discount' => 1660,
            'payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0],
        ])->assertCreated()
            ->assertJsonPath('grandTotal', 12400)
            ->assertJsonPath('paid', 0)
            ->assertJsonPath('changeDue', 0)
            ->assertJsonPath('paymentStatus', 'due');
    }

    public function test_a_sale_paid_in_dollars_is_charged_exactly(): void
    {
        $this->openRegister();
        $sale = $this->sell('FISH-001', 1, [
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 12340, 'round' => false],
        ])->assertCreated()
            ->assertJsonPath('totalBeforeRounding', 12340)
            ->assertJsonPath('rounding', 0)
            ->assertJsonPath('roundCash', false)
            ->assertJsonPath('grandTotal', 12340)
            ->assertJsonPath('paid', 12340)
            ->assertJsonPath('changeBeforeRounding', 0)
            ->assertJsonPath('changeDue', 0)
            ->assertJsonPath('paymentStatus', 'paid');

        $this->assertDatabaseHas('sales', [
            'id' => $sale->json('id'),
            'round_cash' => false,
            'grand_total' => 12340,
        ]);
    }

    public function test_an_exact_sale_keeps_its_rule_when_recut(): void
    {
        $this->openRegister();
        $sale = $this->sell('FISH-001', 1, [
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 12340, 'round' => false],
        ])->assertCreated();

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$sale->json('id')}", [
            'items' => [[
                'product_id' => $this->product('FISH-001')->id,
                'quantity' => 1,
                'price' => 14000,
            ]],
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tendered_riel' => 13660],
        ])->assertOk()
            ->assertJsonPath('roundCash', false)
            ->assertJsonPath('totalBeforeRounding', 12340)
            ->assertJsonPath('grandTotal', 12340)
            ->assertJsonPath('changeBeforeRounding', 1320)
            ->assertJsonPath('changeDue', 1320);
    }

    public function test_an_exact_sale_can_switch_back_to_rounding(): void
    {
        $this->openRegister();
        $sale = $this->sell('FISH-001', 1, [
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 12340, 'round' => false],
        ])->assertCreated();

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$sale->json('id')}", [
            'items' => [[
                'product_id' => $this->product('FISH-001')->id,
                'quantity' => 1,
                'price' => 14000,
            ]],
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tendered_riel' => 13660, 'round' => true],
        ])->assertOk()
            ->assertJsonPath('roundCash', true)
            ->assertJsonPath('grandTotal', 12400)
            ->assertJsonPath('changeDue', 1200);
    }

    public function test_recutting_a_sale_rounds_again(): void
    {
        $this->openRegister();
        $sale = $this->sell('FISH-001', 1)->assertCreated(); // 14,000

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$sale->json('id')}", [
            'items' => [[
                'product_id' => $this->product('FISH-001')->id,
                'quantity' => 1,
                'price' => 14000,
            ]],
            'discount' => 1660,
            'payment' => ['method' => 'Cash', 'tendered_riel' => 13660],
        ])->assertOk()
            ->assertJsonPath('totalBeforeRounding', 12340)
            ->assertJsonPath('grandTotal', 12400)
            ->assertJsonPath('paid', 12400)
            ->assertJsonPath('changeBeforeRounding', 1260)
            ->assertJsonPath('changeDue', 1200);

        $this->assertSame(12400, (int) Sale::find($sale->json('id'))->grand_total);
    }
}