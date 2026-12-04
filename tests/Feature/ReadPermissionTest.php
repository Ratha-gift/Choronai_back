<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserGroup;

/**
 * Reading a list needs its own permission: the UI may hide a page, but the
 * API must refuse it too. The POS lists also accept `sales.pos`.
 */
class ReadPermissionTest extends ApiTestCase
{
    private function userInGroup(string $name, array $permissions): User
    {
        $group = UserGroup::create(['name' => $name, 'permissions' => $permissions]);

        return User::create([
            'first_name' => ucfirst($name),
            'username' => $name,
            'password' => 'secret123',
            'group_id' => $group->id,
        ]);
    }

    public function test_a_cashier_reads_the_pos_lists_but_not_settings_or_suppliers(): void
    {
        $this->actingAsUser('cashier01');

        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/products/'.$this->product('MEAT-001')->id)->assertOk();
        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/member-cards/by-code/00001')->assertOk();

        // Settings lists, suppliers and other staff's shifts stay closed.
        // Branches and warehouses are POS inputs, so sales.pos reads them.
        $this->getJson('/api/v1/suppliers')->assertForbidden();
        $this->getJson('/api/v1/branches')->assertOk();
        $this->getJson('/api/v1/branches/'.$this->warehouse('CEN')->branch_id)->assertOk();
        $this->getJson('/api/v1/warehouses')->assertOk();
        $this->getJson('/api/v1/registers')->assertForbidden();
        $supplier = \App\Models\Supplier::firstOrFail();
        $this->getJson('/api/v1/suppliers/'.$supplier->id)->assertForbidden();
    }

    public function test_stock_staff_reads_stock_inputs_but_not_customers(): void
    {
        $this->actingAsUser($this->userInGroup('stockie', [
            'products.view', 'stock.view', 'stock.add', 'stock.receive',
        ])->username);

        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/suppliers')->assertOk();
        $this->getJson('/api/v1/categories')->assertOk();

        $this->getJson('/api/v1/customers')->assertForbidden();
        $this->getJson('/api/v1/member-cards')->assertForbidden();
    }

    public function test_a_user_without_permissions_reads_nothing(): void
    {
        $this->actingAsUser($this->userInGroup('plain', [])->username);

        foreach (['products', 'customers', 'suppliers', 'branches', 'currencies', 'registers'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertForbidden();
        }

        $this->getJson('/api/v1/member-cards/by-code/00001')->assertForbidden();
        $this->getJson('/api/v1/products/'.$this->product('MEAT-001')->id)->assertForbidden();
    }

    public function test_any_settings_permission_opens_the_settings_lists(): void
    {
        $this->actingAsUser($this->userInGroup('settingspos', ['settings.pos'])->username);

        $this->getJson('/api/v1/branches')->assertOk();
        $this->getJson('/api/v1/warehouses')->assertOk();
        // Not a settings list.
        $this->getJson('/api/v1/suppliers')->assertForbidden();
    }

    public function test_the_owner_reads_every_list(): void
    {
        $this->actingAsUser('admin021');

        foreach (['products', 'customers', 'suppliers', 'branches', 'registers', 'member-cards'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertOk();
        }
    }
}
