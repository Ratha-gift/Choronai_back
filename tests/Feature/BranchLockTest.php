<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Models\UserGroup;

/** Staff kept to their branch cannot use another branch's warehouse. */
class BranchLockTest extends ApiTestCase
{
    private function cashierOfCentral(): User
    {
        User::where('username', 'cashier01')->update(['branch' => 'Central']);

        return $this->actingAsUser('cashier01');
    }

    public function test_register_opens_only_in_the_own_branch(): void
    {
        $this->cashierOfCentral();
        $this->postJson('/api/v1/registers/open', ['warehouseId' => $this->warehouse('MAIN')->id, 'cashInHand' => 0])
            ->assertForbidden();
        $this->postJson('/api/v1/registers/open', ['warehouseId' => $this->warehouse('CEN')->id, 'cashInHand' => 0])
            ->assertCreated();
    }

    public function test_user_without_branch_may_use_any_warehouse(): void
    {
        $user = $this->actingAsUser('cashier01');
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('MAIN')->id));
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('CEN')->id));
    }

    public function test_owner_with_a_branch_still_sees_all(): void
    {
        User::where('username', 'admin021')->update(['branch' => 'Central']);
        $admin = $this->actingAsUser('admin021');
        $this->assertTrue($admin->mayUseWarehouse($this->warehouse('MAIN')->id));
    }

    public function test_an_unknown_branch_blocks_instead_of_allowing_all(): void
    {
        User::where('username', 'cashier01')->update(['branch' => 'Nowhere']);
        $user = $this->actingAsUser('cashier01');
        $this->assertFalse($user->mayUseWarehouse($this->warehouse('CEN')->id));
        // The name is matched without case or surrounding spaces.
        User::where('username', 'cashier01')->update(['branch' => '  central ']);
        $user->refresh();
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('CEN')->id));
    }

    public function test_group_branch_access_list_limits_the_warehouses(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $central = Branch::where('name', 'Central')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'branches.'.$central->id]]);
        $user = $this->actingAsUser('cashier01');
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('CEN')->id));
        $this->assertFalse($user->mayUseWarehouse($this->warehouse('MAIN')->id));
    }

    public function test_see_all_branches_ignores_the_group_branch_list(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $central = Branch::where('name', 'Central')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'branches.'.$central->id, 'branches.all']]);
        $user = $this->actingAsUser('cashier01');
        $this->assertTrue($user->mayUseWarehouse($this->warehouse('MAIN')->id));
    }

    public function test_a_user_cannot_be_put_in_a_branch_outside_the_group_list(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $central = Branch::where('name', 'Central')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'branches.'.$central->id]]);
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/users/{$cashier->id}", ['branch' => 'Elsewhere'])->assertStatus(422);
        $this->patchJson("/api/v1/users/{$cashier->id}", ['branch' => 'Central'])->assertOk();
        $this->assertSame('Central', $cashier->fresh()->branch);
    }

    public function test_owner_can_save_branch_access_ticks_for_a_group(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $central = Branch::where('name', 'Central')->firstOrFail();
        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/user-groups/{$sale->id}/permissions", [
            'permissions' => [...$sale->permissions, 'branches.'.$central->id],
        ])->assertOk();
        $this->assertContains('branches.'.$central->id, $sale->fresh()->permissions);
    }
}
