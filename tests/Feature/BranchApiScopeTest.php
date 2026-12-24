<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Device;
use App\Models\MemberCard;
use App\Models\ProductReward;
use App\Models\Register;
use App\Models\RewardEntry;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockDocument;
use App\Models\SuspendedSale;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Branch-limited staff must not read or change another branch's rows through
 * the REST API (not only the workspace snapshot), and renaming a branch must
 * keep its name-based staff attached to the same warehouses.
 */
class BranchApiScopeTest extends ApiTestCase
{
    private function centralStaff(): User
    {
        $group = UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => array_values(array_unique([...$group->permissions,
            'sales.view', 'sales.edit', 'sales.registers', 'stock.view', 'stock.edit',
            'stock.delete', 'settings.pos', 'memberCards.redeem',
        ]))]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);

        return $this->actingAsUser('cashier01');
    }

    private function saleIn(string $warehouse, string $reference): Sale
    {
        return Sale::create([
            'reference' => $reference, 'date' => now(),
            'warehouse_id' => $this->warehouse($warehouse)->id,
            'total' => 32000, 'grand_total' => 32000, 'paid' => 32000, 'status' => 'completed',
        ]);
    }

    private function document(string $kind, string $warehouse, string $reference, ?string $to = null, string $status = 'completed'): StockDocument
    {
        return StockDocument::create([
            'kind' => $kind, 'reference' => $reference, 'date' => now(),
            'warehouse_id' => $this->warehouse($warehouse)->id,
            'to_warehouse_id' => $to ? $this->warehouse($to)->id : null,
            'status' => $status, 'workflow' => 'controlled', 'created_by' => User::where('username', 'admin021')->value('id'),
        ]);
    }

    public function test_branch_staff_rest_lists_only_return_their_branch(): void
    {
        $admin = $this->actingAsUser('admin021');
        $main = $this->warehouse('MAIN');
        $cen = $this->warehouse('CEN');
        $riverside = Branch::create(['name' => 'Riverside']);
        $riv = Warehouse::create(['code' => 'RIV', 'name' => 'Riverside branch', 'type' => 'branch', 'branch_id' => $riverside->id]);

        $this->saleIn('MAIN', 'SALE/MAIN/API');
        $cenSale = $this->saleIn('CEN', 'SALE/CEN/API');
        $mainSale = Sale::where('reference', 'SALE/MAIN/API')->firstOrFail();
        SaleReturn::create([
            'reference' => 'RET/MAIN/API', 'date' => now(), 'warehouse_id' => $main->id,
            'sale_id' => $mainSale->id, 'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed',
        ]);
        $cenReturn = SaleReturn::create([
            'reference' => 'RET/CEN/API', 'date' => now(), 'warehouse_id' => $cen->id,
            'sale_id' => $cenSale->id, 'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed',
        ]);

        $this->document('receive', 'MAIN', 'RCV/MAIN/API');
        $this->document('receive', 'CEN', 'RCV/CEN/API');
        $this->document('adjustment', 'MAIN', 'ADJ/MAIN/API', status: 'pending');
        $this->document('adjustment', 'CEN', 'ADJ/CEN/API', status: 'pending');
        $mainOnlyIssue = $this->document('issue', 'MAIN', 'ISS/MAIN-RIV/API', 'RIV', 'pending');
        StockDocument::create([
            'kind' => 'issue', 'reference' => 'ISS/CEN-MAIN/API', 'date' => now(),
            'warehouse_id' => $cen->id, 'to_warehouse_id' => $main->id,
            'status' => 'pending', 'workflow' => 'controlled',
        ]);

        $mainRegister = Register::create([
            'user_id' => $admin->id, 'warehouse_id' => $main->id, 'status' => 'closed',
            'opened_at' => now(), 'cash_in_hand' => 0,
        ]);
        $cenRegister = Register::create([
            'user_id' => $admin->id, 'warehouse_id' => $cen->id, 'status' => 'closed',
            'opened_at' => now(), 'cash_in_hand' => 0,
        ]);

        $card = MemberCard::where('card_no', '00001')->firstOrFail();
        RewardEntry::create(['event_key' => 'earn-main-api', 'kind' => 'earn', 'member_card_id' => $card->id,
            'warehouse_id' => $main->id, 'points' => 5]);
        RewardEntry::create(['event_key' => 'earn-cen-api', 'kind' => 'earn', 'member_card_id' => $card->id,
            'warehouse_id' => $cen->id, 'points' => 5]);

        $beef = $this->product('MEAT-001');
        $stock = app(StockService::class);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $main->id, [[
            'product_id' => $beef->id, 'quantity' => 1, 'expiry' => '2027-01-31',
        ]]);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $cen->id, [[
            'product_id' => $beef->id, 'quantity' => 1, 'expiry' => '2027-02-28',
        ]]);

        $cashier = $this->centralStaff();
        SuspendedSale::create(['warehouse_id' => $main->id, 'created_by' => $admin->id, 'items' => [], 'total' => 0]);
        SuspendedSale::create(['warehouse_id' => $cen->id, 'created_by' => $admin->id, 'items' => [], 'total' => 0]);
        $ownCen = SuspendedSale::create(['warehouse_id' => $cen->id, 'created_by' => $cashier->id, 'items' => [], 'total' => 0]);
        SuspendedSale::create(['warehouse_id' => $main->id, 'created_by' => $cashier->id, 'items' => [], 'total' => 0]);

        $levels = $this->getJson('/api/v1/stock/levels')->assertOk()->json('rows');
        $this->assertNotEmpty($levels);
        $this->assertSame([$cen->id], array_values(array_unique(array_column($levels, 'warehouseId'))));

        $movements = $this->getJson('/api/v1/products/'.$beef->id.'/movements')->assertOk()->json('rows');
        $this->assertNotEmpty($movements);
        $this->assertSame([$cen->id], array_values(array_unique(array_column($movements, 'warehouseId'))));

        $lots = $this->getJson('/api/v1/products/'.$beef->id.'/stock-lots')->assertOk()->json('lots');
        $this->assertNotEmpty($lots);
        $this->assertSame([$cen->id], array_values(array_unique(array_column($lots, 'warehouseId'))));
        $this->getJson('/api/v1/products/'.$beef->id.'/stock-lots?warehouse_id='.$main->id)->assertForbidden();

        $receives = $this->getJson('/api/v1/stock/receives')->assertOk()->json('rows');
        $this->assertSame(['RCV/CEN/API'], array_column($receives, 'reference'));

        $issues = $this->getJson('/api/v1/stock/issues')->assertOk()->json('rows');
        $issueReferences = array_column($issues, 'reference');
        $this->assertContains('ISS/CEN-MAIN/API', $issueReferences);
        $this->assertNotContains('ISS/MAIN-RIV/API', $issueReferences);
        $this->getJson("/api/v1/stock/issues/{$mainOnlyIssue->id}")->assertForbidden();

        $adjustments = $this->getJson('/api/v1/stock/adjustments')->assertOk()->json('rows');
        $this->assertSame(['ADJ/CEN/API'], array_column($adjustments, 'reference'));

        $sales = $this->getJson('/api/v1/sales')->assertOk()->json('rows');
        $this->assertSame(['SALE/CEN/API'], array_column($sales, 'reference'));

        $returns = $this->getJson('/api/v1/sale-returns')->assertOk()->json('rows');
        $this->assertSame(['RET/CEN/API'], array_column($returns, 'reference'));
        $mainReturn = SaleReturn::where('reference', 'RET/MAIN/API')->firstOrFail();
        $this->getJson("/api/v1/sale-returns/{$mainReturn->id}")->assertForbidden();
        $this->getJson("/api/v1/sale-returns/{$cenReturn->id}")->assertOk();

        $registers = $this->getJson('/api/v1/registers')->assertOk()->json('rows');
        $this->assertSame([$cenRegister->id], array_column($registers, 'id'));
        $this->assertNotContains($mainRegister->id, array_column($registers, 'id'));

        $history = $this->getJson("/api/v1/member-cards/{$card->id}/history")->assertOk()->json('rows');
        $this->assertSame(['earn-cen-api'], array_column($history, 'eventKey'));
        $this->assertSame([$cen->id], array_values(array_unique(array_column($history, 'warehouseId'))));

        $suspended = $this->getJson('/api/v1/suspended-sales')->assertOk()->json('rows');
        $this->assertSame([$ownCen->id], array_column($suspended, 'id'));
    }

    public function test_branch_staff_cannot_change_another_branch_stock_expiry_or_reward(): void
    {
        $main = $this->warehouse('MAIN');
        $cen = $this->warehouse('CEN');
        $beef = $this->product('MEAT-001');
        $mainAdjustment = $this->document('adjustment', 'MAIN', 'ADJ/MAIN/DEL', status: 'pending');
        $cenAdjustment = $this->document('adjustment', 'CEN', 'ADJ/CEN/DEL', status: 'pending');

        $stock = app(StockService::class);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $main->id, [[
            'product_id' => $beef->id, 'quantity' => 2, 'expiry' => '2027-01-31',
        ]]);
        $stock->apply('stock_document', (string) Str::uuid(), 'receive', $cen->id, [[
            'product_id' => $beef->id, 'quantity' => 2, 'expiry' => '2027-02-28',
        ]]);
        $reward = ProductReward::create([
            'code' => 'BEEF-API', 'name' => 'Beef reward API', 'points' => 10,
            'product_id' => $beef->id, 'quantity' => 0.5,
        ]);
        $card = MemberCard::where('card_no', '00001')->firstOrFail();
        $mainStockBefore = $this->stock('MEAT-001', 'MAIN');
        $cenStockBefore = $this->stock('MEAT-001', 'CEN');

        $this->centralStaff();

        $this->deleteJson("/api/v1/stock/adjustments/{$mainAdjustment->id}")->assertForbidden();
        $this->assertDatabaseHas('stock_documents', ['id' => $mainAdjustment->id, 'deleted_at' => null]);
        $this->deleteJson("/api/v1/stock/adjustments/{$cenAdjustment->id}")->assertNoContent();

        $this->postJson('/api/v1/products/'.$beef->id.'/stock-lots', [
            'warehouseId' => $main->id, 'expiry' => '2027-01-31', 'newExpiry' => '2027-03-31',
        ])->assertForbidden();
        $this->assertArrayHasKey('2027-01-31', $stock->remainingLots($beef->id, $main->id));

        $this->postJson("/api/v1/member-cards/{$card->id}/redeem", [
            'id' => (string) Str::uuid(), 'rewardId' => $reward->id, 'warehouseId' => $main->id,
        ])->assertForbidden();
        $this->assertSame(860, $card->refresh()->award_points);
        $this->assertSame($mainStockBefore, $this->stock('MEAT-001', 'MAIN'));

        $this->postJson("/api/v1/member-cards/{$card->id}/redeem", [
            'id' => (string) Str::uuid(), 'rewardId' => $reward->id, 'warehouseId' => $cen->id,
        ])->assertCreated();
        $this->assertSame(850, $card->refresh()->award_points);
        $this->assertSame($cenStockBefore - 0.5, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_branch_staff_cannot_refund_another_branch_sale(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('MAIN');
        $mainSale = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $mainStockBefore = $this->stock('MEAT-001', 'MAIN');
        $beef = $this->product('MEAT-001');

        $this->centralStaff();
        $this->openRegister('CEN');

        $body = [
            'saleId' => $mainSale, 'warehouseId' => $this->warehouse('CEN')->id,
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ];
        $this->postJson('/api/v1/sale-returns', $body)->assertForbidden();
        $this->assertSame(0, SaleReturn::where('sale_id', $mainSale)->count());
        $this->assertSame($mainStockBefore, $this->stock('MEAT-001', 'MAIN'));

        $ownSale = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $this->postJson('/api/v1/sale-returns', [
            ...$body, 'saleId' => $ownSale, 'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated();
    }

    public function test_branch_staff_cannot_use_another_branch_pos_register_or_device(): void
    {
        $admin = $this->actingAsUser('admin021');
        $main = $this->warehouse('MAIN');
        $cen = $this->warehouse('CEN');
        $mainRegister = Register::create([
            'user_id' => $admin->id, 'warehouse_id' => $main->id, 'status' => 'open',
            'opened_at' => now(), 'cash_in_hand' => 0,
        ]);
        $cenRegister = Register::create([
            'user_id' => $admin->id, 'warehouse_id' => $cen->id, 'status' => 'open',
            'opened_at' => now(), 'cash_in_hand' => 0,
        ]);
        $mainDevice = Device::create([
            'name' => 'Main till', 'warehouse_id' => $main->id, 'reference_prefix' => 'MT1',
        ]);
        $cenDevice = Device::create([
            'name' => 'Central till', 'warehouse_id' => $cen->id, 'reference_prefix' => 'CT1',
        ]);

        $this->centralStaff();

        $this->getJson('/api/v1/pos/bootstrap?warehouse_id='.$main->id)->assertForbidden();
        $this->getJson('/api/v1/pos/bootstrap?warehouse_id='.$cen->id)->assertOk();

        $this->postJson('/api/v1/pos/devices', [
            'name' => 'Central till 2', 'warehouseId' => $main->id, 'referencePrefix' => 'CT2',
        ])->assertForbidden();
        $this->postJson('/api/v1/pos/devices', [
            'name' => 'Central till 2', 'warehouseId' => $cen->id, 'referencePrefix' => 'CT2',
        ])->assertCreated();
        $devices = $this->getJson('/api/v1/pos/devices')->assertOk()->json('rows');
        $this->assertSame([$cenDevice->id, Device::where('reference_prefix', 'CT2')->value('id')],
            array_column($devices, 'id'));
        $this->assertNotContains($mainDevice->id, array_column($devices, 'id'));

        $this->postJson('/api/v1/pos/sync', ['deviceId' => $mainDevice->id])->assertForbidden();

        $this->getJson("/api/v1/registers/{$mainRegister->id}/summary")->assertForbidden();
        $this->postJson("/api/v1/registers/{$mainRegister->id}/close", ['countedRiel' => 0])->assertForbidden();
        $this->assertDatabaseHas('registers', ['id' => $mainRegister->id, 'status' => 'open']);
        $this->getJson("/api/v1/registers/{$cenRegister->id}/summary")->assertOk();
    }

    public function test_suspended_sales_are_limited_to_the_cashiers_branch(): void
    {
        $admin = $this->actingAsUser('admin021');
        $cashier = $this->centralStaff();
        $main = $this->warehouse('MAIN');
        $cen = $this->warehouse('CEN');
        $adminMain = SuspendedSale::create(['warehouse_id' => $main->id, 'created_by' => $admin->id, 'items' => [], 'total' => 0]);
        $adminCen = SuspendedSale::create(['warehouse_id' => $cen->id, 'created_by' => $admin->id, 'items' => [], 'total' => 0]);
        $own = SuspendedSale::create(['warehouse_id' => $cen->id, 'created_by' => $cashier->id, 'items' => [], 'total' => 0]);

        $this->postJson('/api/v1/suspended-sales', [
            'warehouseId' => $main->id, 'items' => [['productId' => $this->product('MEAT-001')->id, 'quantity' => 1, 'price' => 32000]],
            'total' => 32000,
        ])->assertForbidden();
        $this->postJson('/api/v1/suspended-sales', [
            'warehouseId' => $cen->id, 'items' => [['productId' => $this->product('MEAT-001')->id, 'quantity' => 1, 'price' => 32000]],
            'total' => 32000,
        ])->assertCreated();

        $this->deleteJson("/api/v1/suspended-sales/{$adminMain->id}")->assertForbidden();
        $this->assertDatabaseHas('suspended_sales', ['id' => $adminMain->id]);
        $this->deleteJson("/api/v1/suspended-sales/{$own->id}")->assertNoContent();
        $this->deleteJson("/api/v1/suspended-sales/{$adminCen->id}")->assertNoContent();
    }

    public function test_renaming_a_branch_keeps_its_staff_attached_to_the_branch(): void
    {
        $group = UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => array_values(array_unique([...$group->permissions, 'sales.view']))]);
        User::where('username', 'cashier01')->update(['branch' => ' central ']);
        $branch = Branch::where('name', 'Central')->firstOrFail();
        $cen = $this->warehouse('CEN');
        $main = $this->warehouse('MAIN');
        $sale = $this->saleIn('CEN', 'SALE/CEN/RENAME');
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $this->assertTrue($cashier->mayUseWarehouse($cen->id));
        $this->assertFalse($cashier->mayUseWarehouse($main->id));

        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/branches/{$branch->id}", ['name' => 'Central Renamed'])->assertOk();

        $cashier->refresh();
        $this->assertSame('Central Renamed', $cashier->branch);
        $this->assertTrue($cashier->mayUseWarehouse($cen->id));
        $this->assertFalse($cashier->mayUseWarehouse($main->id));
        $this->assertSame([$cen->id], $cashier->allowedWarehouseIds());

        $this->actingAsUser('cashier01');
        $sales = $this->getJson('/api/v1/sales')->assertOk()->json('rows');
        $this->assertContains($sale->id, array_column($sales, 'id'));
        $workspace = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $this->assertContains($sale->id, array_column($workspace['choronai-sales-v1'], 'id'));
    }

    public function test_branch_staff_only_sees_stock_of_their_own_warehouses_in_products(): void
    {
        $main = $this->warehouse('MAIN');
        $cen = $this->warehouse('CEN');
        $beef = $this->product('MEAT-001');
        $cenStock = $this->stock('MEAT-001', 'CEN');
        $mainStock = $this->stock('MEAT-001', 'MAIN');

        $this->centralStaff();

        $rows = $this->getJson('/api/v1/products?warehouse_id='.$cen->id)->assertOk()->json('rows');
        $row = collect($rows)->firstWhere('sku', 'MEAT-001');
        $this->assertNotNull($row);
        $this->assertSame([$cen->id], array_keys($row['stock']));
        $this->assertSame($cenStock, (float) $row['quantity']);
        $this->assertArrayNotHasKey($main->id, $row['stock']);

        $all = $this->getJson('/api/v1/products?search=MEAT-001')->assertOk()->json('rows.0');
        $this->assertSame([$cen->id], array_keys($all['stock']));
        $this->assertSame($cenStock, (float) $all['quantity']);

        $this->getJson('/api/v1/products?warehouse_id='.$main->id)->assertForbidden();
        $this->getJson('/api/v1/products/'.$beef->id.'?warehouse_id='.$main->id)->assertForbidden();

        $single = $this->getJson('/api/v1/products/'.$beef->id.'?warehouse_id='.$cen->id)->assertOk()->json();
        $this->assertSame([$cen->id], array_keys($single['stock']));
        $this->assertSame($cenStock, (float) $single['quantity']);
        $this->assertGreaterThan($cenStock, $cenStock + $mainStock);
    }

    public function test_workspace_branch_rename_cascades_users_and_returns_them(): void
    {
        $group = UserGroup::where('name', 'sale')->firstOrFail();
        $group->update(['permissions' => array_values(array_unique([...$group->permissions, 'sales.view']))]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);
        $branch = Branch::where('name', 'Central')->firstOrFail();
        $cen = $this->warehouse('CEN');

        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $saleId = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $baseline = $snapshot['revision'];
        $branchRow = collect($snapshot['data']['choronai-branches-v1'])->firstWhere('id', $branch->id);
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $cashierRow = collect($snapshot['data']['choronai-users-v1'])->firstWhere('id', $cashier->id);
        $this->assertSame('Central', $cashierRow['branch']);
        $branchRow['name'] = 'Central Workspace';

        // The browser may send both the branch and a stale user row in one commit.
        $patched = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $baseline, 'partial' => true, 'patch' => true,
            'ops' => [
                'choronai-branches-v1' => ['rows' => ['upsert' => [$branchRow], 'remove' => []]],
                'choronai-users-v1' => ['rows' => ['upsert' => [$cashierRow], 'remove' => []]],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $cashier->id, 'branch' => 'Central Workspace']);
        $returnedUsers = collect($patched->json('data.choronai-users-v1') ?? [])->keyBy('id');
        $this->assertSame('Central Workspace', $returnedUsers[$cashier->id]['branch'] ?? null);
        $this->assertTrue($cashier->refresh()->mayUseWarehouse($cen->id));

        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $freshUsers = collect($fresh['data']['choronai-users-v1'])->keyBy('id');
        $this->assertSame('Central Workspace', $freshUsers[$cashier->id]['branch']);
        $freshBranches = collect($fresh['data']['choronai-branches-v1'])->keyBy('id');
        $this->assertSame('Central Workspace', $freshBranches[$branch->id]['name']);

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$baseline)->assertOk()->json();
        $deltaUsers = collect($delta['data']['choronai-users-v1'] ?? [])->keyBy('id');
        $this->assertSame('Central Workspace', $deltaUsers[$cashier->id]['branch'] ?? null);

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $workspace = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $this->assertContains($saleId, array_column($workspace['choronai-sales-v1'], 'id'));
        $this->assertSame([$cen->id], $cashier->refresh()->allowedWarehouseIds());
    }
}
