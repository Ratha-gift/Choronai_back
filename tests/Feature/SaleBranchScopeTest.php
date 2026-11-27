<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserGroup;

/**
 * A staff member kept to one branch must not see or touch another branch's
 * sale over the API — not even to read it. The owner (branches.all) still
 * reaches every branch.
 */
class SaleBranchScopeTest extends ApiTestCase
{
    /** Grants the sale group the sale permissions and pins cashier01 to Central. */
    private function centralStaff(): User
    {
        $group = UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => [...$group->permissions,
            'sales.view', 'sales.edit', 'sales.delete', 'sales.payments',
        ]]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);

        return $this->actingAsUser('cashier01');
    }

    private function saleInMain(): string
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('MAIN');

        return $this->sell('MEAT-001', 1)->assertCreated()->json('id');
    }

    public function test_a_locked_user_cannot_read_review_or_delete_another_branch_sale(): void
    {
        $id = $this->saleInMain();
        $this->centralStaff();

        $this->getJson("/api/v1/sales/{$id}")->assertForbidden();
        $this->postJson("/api/v1/sales/{$id}/review")->assertForbidden();
        $this->deleteJson("/api/v1/sales/{$id}")->assertForbidden();
        $this->assertDatabaseHas('sales', ['id' => $id]);
    }

    public function test_a_locked_user_cannot_add_a_payment_to_another_branch_sale(): void
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('MAIN');
        $id = $this->sell('MEAT-001', 1, [
            'payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0],
        ])->assertCreated()->json('id');

        $this->centralStaff();
        $this->postJson("/api/v1/sales/{$id}/payments", ['method' => 'Cash', 'amount' => 1000])
            ->assertForbidden();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_the_same_user_still_works_with_their_own_branch(): void
    {
        $this->centralStaff();
        $this->openRegister('CEN');
        $id = $this->sell('MEAT-001', 1)->assertCreated()->json('id');

        $this->getJson("/api/v1/sales/{$id}")->assertOk();
        $this->postJson("/api/v1/sales/{$id}/review")->assertOk();
    }

    public function test_the_owner_still_reaches_every_branch(): void
    {
        $id = $this->saleInMain();
        $this->actingAsUser('admin021');

        $this->getJson("/api/v1/sales/{$id}")->assertOk();
    }

    public function test_an_invoice_moved_to_another_branch_locks_out_its_cashier(): void
    {
        $cashier = $this->centralStaff();
        $this->openRegister('CEN');
        $id = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $payment = Payment::where('sale_id', $id)->value('id');

        // The owner moves the invoice to the main warehouse afterwards.
        Sale::whereKey($id)->update(['warehouse_id' => $this->warehouse('MAIN')->id]);

        $this->assertSame($cashier->id, Sale::whereKey($id)->value('created_by'));
        $this->patchJson("/api/v1/sales/{$id}/payments/{$payment}", ['method' => 'Card'])
            ->assertForbidden();
    }
}
