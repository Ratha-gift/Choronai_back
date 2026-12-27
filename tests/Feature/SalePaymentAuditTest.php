<?php

namespace Tests\Feature;

/** Sale payments added later keep their note, creator and headline method. */
class SalePaymentAuditTest extends ApiTestCase
{
    public function test_later_payments_keep_notes_author_and_update_the_headline(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $sale = $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0],
        ])->assertCreated()->assertJsonPath('paymentMethod', 'Not yet paid');
        $id = $sale->json('id');
        $total = (int) $sale->json('grandTotal');

        $first = $this->postJson("/api/v1/sales/{$id}/payments", [
            'method' => 'Cash', 'amount' => 10000, 'note' => 'first part',
        ])->assertOk()
            ->assertJsonPath('paymentMethod', 'Cash')
            ->assertJsonPath('paymentStatus', 'partial')
            ->assertJsonPath('balance', max(0, $total - 10000));
        $this->assertDatabaseHas('payments', [
            'sale_id' => $id, 'method' => 'Cash', 'amount' => 10000, 'note' => 'first part',
        ]);

        $this->postJson("/api/v1/sales/{$id}/payments", [
            'method' => 'ABA / KHQR', 'amount' => $total - 10000, 'note' => 'paid at counter',
        ])->assertOk()
            ->assertJsonPath('paymentMethod', 'Mixed')
            ->assertJsonPath('paymentStatus', 'paid')
            ->assertJsonPath('balance', 0);

        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $row = collect($data['choronai-sales-v1'])->firstWhere('id', $id);
        $this->assertSame('Mixed', $row['paymentMethod']);
        $this->assertSame(0, $row['balance']);
        $this->assertCount(2, $row['payments']);
        $this->assertSame('first part', $row['payments'][0]['note']);
        $this->assertSame('paid at counter', $row['payments'][1]['note']);
        $this->assertSame('admin021', $row['payments'][0]['createdBy']);
        $this->assertSame('admin021', $row['payments'][1]['createdBy']);
    }

    public function test_correcting_a_split_sale_method_keeps_the_headline_accurate(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->postJson('/api/v1/sales', [
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
            'payment' => ['method' => 'Mixed', 'tenderedRiel' => $beef->price, 'round' => false],
            'payments' => [
                ['method' => 'Cash', 'amount' => 12000],
                ['method' => 'Card', 'amount' => $beef->price - 12000],
            ],
        ])->assertCreated();
        $id = $sale->json('id');
        $payments = collect($sale->json('payments'));
        $card = $payments->firstWhere('method', 'Card');

        $this->patchJson("/api/v1/sales/{$id}/payments/{$card['id']}", ['method' => 'Cash'])
            ->assertOk()
            ->assertJsonPath('paymentMethod', 'Cash');
        $this->assertDatabaseHas('sales', ['id' => $id, 'payment_method' => 'Cash']);
    }

    public function test_pos_only_user_cannot_read_another_cashiers_sale(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $theirs = $this->sell('MEAT-001', 1)->assertCreated()->json('id');

        $group = \App\Models\UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => array_values(array_diff($group->permissions, ['sales.view']))]);
        $this->actingAsUser('cashier01');
        $this->getJson("/api/v1/sales/{$theirs}")->assertForbidden();

        $this->openRegister('CEN');
        $own = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $this->getJson("/api/v1/sales/{$own}")->assertOk();
    }
}
