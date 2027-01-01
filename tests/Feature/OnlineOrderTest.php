<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Currency;
use App\Models\OnlineOrder;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;
use App\Support\Settings;
use Laravel\Sanctum\Sanctum;

class OnlineOrderTest extends ApiTestCase
{
    private function makeUser(string $username, array $permissions, ?string $branch = null): User
    {
        $group = UserGroup::create(['name' => $username.'-group', 'permissions' => $permissions]);

        return User::create([
            'first_name' => ucfirst($username),
            'last_name' => 'Test',
            'username' => $username,
            'password' => 'secret123',
            'group_id' => $group->id,
            'branch' => $branch ?? '',
        ]);
    }

    private function pay(array $extra = [])
    {
        return [
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 100000, 'round' => true],
            ...$extra,
        ];
    }

    public function test_order_entry_locks_quoted_price_and_confirm_payment_creates_one_real_sale(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $register = $this->openRegister(cash: 10000);
        $cen = $this->warehouse('CEN');

        $created = $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'customerName' => 'Dara Online',
            'customerPhone' => '012 999 888',
            'channel' => 'app',
            'deliveryAddress' => 'Street 1, Phnom Penh',
            'houseNo' => '12B',
            'streetNo' => '271',
            'note' => 'Call on arrival',
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 1, 'note' => 'ហាន់, យកស្ករចេញ']],
            'discount' => 4000,
            'shipping' => 5050,
        ])->assertCreated()
            ->assertJsonPath('status', 'new')
            ->assertJsonPath('customerName', 'Dara Online')
            ->assertJsonPath('channel', 'app')
            ->assertJsonPath('houseNo', '12B')
            ->assertJsonPath('streetNo', '271')
            ->assertJsonPath('items.0.price', 32000)
            ->assertJsonPath('items.0.note', 'ហាន់, យកស្ករចេញ')
            ->assertJsonPath('total', 64000)
            ->assertJsonPath('discount', 4000)
            ->assertJsonPath('shipping', 5050)
            ->assertJsonPath('grandTotal', 65050)
            ->assertJsonCount(0, 'warnings');

        $orderId = $created->json('id');
        $this->assertStringStartsWith('ONL/', $created->json('reference'));
        // Unpaid orders stay out of sales, stock and the register.
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));

        // The price quoted at entry stays locked even after the shelf price changes.
        $this->patchJson("/api/v1/products/{$beef->id}", ['price' => 40000])->assertOk();

        $this->getJson('/api/v1/online-orders/feed?warehouseId='.$cen->id)
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $orderId);

        // Only the first branch screen claims the automatic order-slip print.
        $this->postJson("/api/v1/online-orders/{$orderId}/slip-printed")
            ->assertOk()->assertJsonPath('claimed', true);
        $this->postJson("/api/v1/online-orders/{$orderId}/slip-printed")
            ->assertOk()->assertJsonPath('claimed', false);
        // A failed print releases the claim so the next poll can try again.
        $this->postJson("/api/v1/online-orders/{$orderId}/release-slip")
            ->assertOk()->assertJsonPath('slipPrintedAt', null);
        $this->postJson("/api/v1/online-orders/{$orderId}/slip-printed")
            ->assertOk()->assertJsonPath('claimed', true);

        $this->postJson("/api/v1/online-orders/{$orderId}/accept")->assertOk()
            ->assertJsonPath('status', 'preparing');
        $this->postJson("/api/v1/online-orders/{$orderId}/ready")->assertOk()
            ->assertJsonPath('status', 'ready');

        // Underpaid payment is refused and rolls back.
        $this->postJson("/api/v1/online-orders/{$orderId}/confirm-payment", [
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 1, 'round' => true],
        ])->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('ready', OnlineOrder::findOrFail($orderId)->status);

        $confirmed = $this->postJson("/api/v1/online-orders/{$orderId}/confirm-payment", $this->pay())
            ->assertOk()
            ->assertJsonPath('order.status', 'completed')
            ->assertJsonPath('order.saleId', fn ($id) => is_string($id))
            ->assertJsonPath('sale.items.0.price', 32000)
            ->assertJsonPath('sale.total', 64000)
            ->assertJsonPath('sale.discount', 4000)
            ->assertJsonPath('sale.shipping', 5050)
            ->assertJsonPath('sale.grandTotal', 65100)
            ->assertJsonPath('sale.paymentStatus', 'paid')
            ->assertJsonPath('sale.needsReview', false);

        $saleId = $confirmed->json('sale.id');
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame($saleId, OnlineOrder::findOrFail($orderId)->sale_id);

        // The sale follows POS rules: rounding, payment row, register and points.
        $sale = Sale::with('payments')->findOrFail($saleId);
        $this->assertSame(65100, (int) $sale->grand_total);
        $this->assertSame('Cash', $sale->payments->first()->method);
        $this->assertSame(65100, (int) $sale->payments->first()->amount);
        $this->assertSame($register, $sale->register_id);
        $this->getJson("/api/v1/registers/{$register}/summary")
            ->assertOk()
            ->assertJsonPath('invoices', 1)
            ->assertJsonPath('totalSales', 65100);

        // A retry returns the same sale without charging stock twice.
        $this->postJson("/api/v1/online-orders/{$orderId}/confirm-payment", $this->pay())
            ->assertOk()
            ->assertJsonPath('sale.id', $saleId);
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));

        $this->postJson("/api/v1/online-orders/{$orderId}/cancel")->assertStatus(409);
        $this->getJson('/api/v1/online-orders/feed?warehouseId='.$cen->id)
            ->assertOk()->assertJsonCount(0, 'orders');
        $this->getJson('/api/v1/online-orders?status=completed')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.id', $orderId);
    }

    public function test_order_form_channel_and_number_fields_have_defaults_and_are_validated(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $cen = $this->warehouse('CEN');

        $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('channel', 'online')
            ->assertJsonPath('houseNo', '')
            ->assertJsonPath('streetNo', '');

        $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'channel' => 'phone',
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('channel');
    }

    public function test_entry_warns_for_low_stock_without_deducting_and_cancel_blocks_payment(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $cen = $this->warehouse('CEN');

        $created = $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'items' => [['productId' => $beef->id, 'quantity' => 31]],
        ])->assertCreated()
            ->assertJsonPath('status', 'new');
        $warnings = $created->json('warnings');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('only 30', $warnings[0]);
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));

        $orderId = $created->json('id');
        $this->postJson("/api/v1/online-orders/{$orderId}/cancel", ['reason' => 'Customer changed mind'])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('cancelReason', 'Customer changed mind');
        // Cancelling twice is safe; paying a cancelled order is refused.
        $this->postJson("/api/v1/online-orders/{$orderId}/cancel")->assertOk()
            ->assertJsonPath('status', 'cancelled');
        $this->openRegister(cash: 10000);
        $this->postJson("/api/v1/online-orders/{$orderId}/confirm-payment", $this->pay())
            ->assertStatus(409);
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_permissions_and_branch_scope_guard_feeds_actions_and_payment(): void
    {
        $beef = $this->product('MEAT-001');
        $cen = $this->warehouse('CEN');
        $takeoBranch = Branch::create(['name' => 'Takeo', 'kind' => 'branch']);
        $takeo = Warehouse::create([
            'code' => 'TKO', 'name' => 'Takeo branch', 'type' => 'branch', 'branch_id' => $takeoBranch->id,
        ]);
        StockLevel::create(['product_id' => $beef->id, 'warehouse_id' => $takeo->id, 'quantity' => 5]);

        $onlineStaff = $this->makeUser('online1', ['onlineOrders.create']);
        $otherOnline = $this->makeUser('online2', ['onlineOrders.create']);
        $centralStaff = $this->makeUser('central1', ['onlineOrders.fulfill'], 'Central');
        $centralCashier = $this->makeUser('centralpay', ['onlineOrders.fulfill', 'sales.pos'], 'Central');

        // Online staff can enter an order for a branch and only see their own orders.
        Sanctum::actingAs($onlineStaff);
        $centralOrder = $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');
        $takeoOrder = $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $takeo->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');
        $this->getJson('/api/v1/online-orders')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/v1/online-orders/feed')->assertStatus(403);

        Sanctum::actingAs($otherOnline);
        $this->getJson('/api/v1/online-orders')->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/online-orders/{$centralOrder}")->assertStatus(403);

        // Central staff only see and act on Central's orders.
        Sanctum::actingAs($centralStaff);
        $this->getJson('/api/v1/online-orders/feed')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $centralOrder);
        $this->getJson('/api/v1/online-orders/feed?warehouseId='.$takeo->id)->assertStatus(403);
        $this->postJson("/api/v1/online-orders/{$takeoOrder}/accept")->assertStatus(403);
        $this->postJson("/api/v1/online-orders/{$takeoOrder}/cancel")->assertStatus(403);
        $this->postJson("/api/v1/online-orders/{$centralOrder}/accept")->assertOk();
        // Fulfilling without POS permission cannot create a Sale.
        $this->postJson("/api/v1/online-orders/{$centralOrder}/confirm-payment", $this->pay())
            ->assertStatus(403);
        // A branch-limited cashier cannot enter an order for another branch.
        $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $takeo->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertStatus(403);

        // The cashier needs an open register at the order's own branch.
        Sanctum::actingAs($centralCashier);
        $this->postJson("/api/v1/online-orders/{$centralOrder}/confirm-payment", $this->pay())
            ->assertStatus(409);
        $this->openRegister('CEN', cash: 10000);
        $this->postJson("/api/v1/online-orders/{$takeoOrder}/confirm-payment", $this->pay())
            ->assertStatus(403);
        $this->postJson("/api/v1/online-orders/{$centralOrder}/confirm-payment", $this->pay([
            'payment' => ['method' => 'Cash', 'tenderedRiel' => 32000, 'round' => true],
        ]))->assertOk()
            ->assertJsonPath('order.status', 'completed')
            ->assertJsonPath('sale.warehouseId', $cen->id);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(5.0, $this->stock('MEAT-001', 'TKO'));
    }

    public function test_settings_switch_turns_online_orders_off_and_back_on(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $cen = $this->warehouse('CEN');

        $this->putJson('/api/v1/settings/system', ['onlineOrdersEnabled' => 'disable'])->assertOk();
        $this->assertFalse(Settings::onlineOrdersEnabled());

        // Every online-orders endpoint is closed while the switch is off.
        $this->getJson('/api/v1/online-orders')->assertForbidden();
        $this->getJson('/api/v1/online-orders/feed?warehouseId='.$cen->id)->assertForbidden();
        $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertForbidden();
        $this->assertDatabaseCount('online_orders', 0);

        $this->putJson('/api/v1/settings/system', ['onlineOrdersEnabled' => 'enable'])->assertOk();
        $this->assertTrue(Settings::onlineOrdersEnabled());
        $this->getJson('/api/v1/online-orders/feed?warehouseId='.$cen->id)->assertOk();
        $this->postJson('/api/v1/online-orders', [
            'warehouseId' => $cen->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1]],
        ])->assertCreated();
    }

    public function test_online_order_staff_get_the_master_data_the_page_needs(): void
    {
        $online = $this->makeUser('onlineworkspace', ['onlineOrders.create']);
        Sanctum::actingAs($online);
        $data = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');

        // The order form needs branch names, products, price lists, customers and the USD rate.
        $this->assertCount(Branch::count(), $data['choronai-branches-v1']);
        $this->assertCount(Warehouse::count(), $data['choronai-warehouses-v1']);
        $this->assertCount(Customer::count(), $data['choronai-customers-v1']);
        $this->assertCount(Currency::count(), $data['choronai-currencies-v1']);
        $this->assertNotEmpty($data['choronai-next-catalog-v1']);
        $this->assertArrayHasKey('choronai-areaCatalogs-v1', $data);
        $this->assertNotEmpty($data['choronai-permissions-v1']);
        $this->assertNotEmpty($data['choronai-users-v1']);
        // Nothing from modules the group has no permission for.
        $this->assertSame([], $data['choronai-sales-v1']);
        $this->assertSame([], $data['choronai-stockIssues-v1']);

        // A branch screen with only fulfill permission can still load its branch and rate.
        $staff = $this->makeUser('branchworkspace', ['onlineOrders.fulfill']);
        Sanctum::actingAs($staff);
        $board = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $this->assertCount(Branch::count(), $board['choronai-branches-v1']);
        $this->assertCount(Warehouse::count(), $board['choronai-warehouses-v1']);
        $this->assertCount(Currency::count(), $board['choronai-currencies-v1']);
    }
}
