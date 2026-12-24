<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Register;
use App\Models\RewardEntry;
use App\Models\Sale;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;

/**
 * A staff member limited to one branch may only read that branch's documents.
 * Products, customers and other master data stay shared for the POS.
 */
class WorkspaceScopeTest extends ApiTestCase
{
    private function saleIn(string $warehouse, string $reference): Sale
    {
        return Sale::create([
            'reference' => $reference, 'date' => now(),
            'warehouse_id' => $this->warehouse($warehouse)->id,
            'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed',
        ]);
    }

    private function registerIn(string $warehouse, User $user): Register
    {
        return Register::create([
            'user_id' => $user->id, 'warehouse_id' => $this->warehouse($warehouse)->id,
            'status' => 'open', 'opened_at' => now(), 'cash_in_hand' => 0,
        ]);
    }

    private function snapshotFor(string $username): array
    {
        $this->actingAsUser($username);

        return $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
    }

    public function test_branch_staff_only_reads_their_branch_documents(): void
    {
        $admin = $this->actingAsUser('admin021');
        $this->saleIn('MAIN', 'SALE/MAIN/1');
        $this->saleIn('CEN', 'SALE/CEN/1');
        $this->registerIn('MAIN', $admin);
        $this->registerIn('CEN', $admin);
        RewardEntry::create(['event_key' => 'earn-main', 'kind' => 'earn', 'points' => 5,
            'warehouse_id' => $this->warehouse('MAIN')->id]);
        RewardEntry::create(['event_key' => 'earn-cen', 'kind' => 'earn', 'points' => 5,
            'warehouse_id' => $this->warehouse('CEN')->id]);
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'sales.view', 'sales.registers']]);

        User::where('username', 'cashier01')->update(['branch' => 'Central']);
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $this->assertTrue($cashier->hasPermission('sales.registers'));
        $this->assertTrue($cashier->mayUseWarehouse($this->warehouse('CEN')->id));
        $this->assertFalse($cashier->mayUseWarehouse($this->warehouse('MAIN')->id));
        $data = $this->snapshotFor('cashier01');

        $this->assertSame(['SALE/CEN/1'], array_column($data['choronai-sales-v1'], 'reference'));
        $this->assertSame([$this->warehouse('CEN')->id],
            array_column($data['choronai-registers-v1'], 'warehouseId'));
        $this->assertSame(['earn-cen'], array_column($data['choronai-rewardLedger-v1'], 'eventId'));
        // Master data is still complete for selling to any customer.
        $this->assertNotEmpty($data['choronai-customers-v1']);
        $this->assertNotEmpty($data['choronai-next-catalog-v1']);
    }

    public function test_branch_staff_sees_transfers_to_and_from_the_branch(): void
    {
        $main = $this->warehouse('MAIN');
        $central = $this->warehouse('CEN');
        $riverside = Branch::create(['name' => 'Riverside']);
        $riv = Warehouse::create(['code' => 'RIV', 'name' => 'Riverside branch', 'type' => 'branch', 'branch_id' => $riverside->id]);

        foreach ([['TRF/TO-CEN', $main, $central], ['TRF/FROM-CEN', $central, $main], ['TRF/RIV', $main, $riv]] as [$reference, $from, $to]) {
            StockDocument::create([
                'kind' => 'issue', 'reference' => $reference, 'date' => now(),
                'warehouse_id' => $from->id, 'to_warehouse_id' => $to->id,
                'status' => 'pending',
            ]);
        }

        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'stock.view']]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);
        $data = $this->snapshotFor('cashier01');

        $references = array_column($data['choronai-stockIssues-v1'], 'reference');
        $this->assertContains('TRF/FROM-CEN', $references);
        $this->assertContains('TRF/TO-CEN', $references);
        $this->assertNotContains('TRF/RIV', $references);
    }

    public function test_staff_without_customer_permission_does_not_receive_customers(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $sale->update(['permissions' => array_values(array_diff($sale->permissions,
            ['customers.view', 'customers.add', 'sales.pos', 'memberCards.view', 'memberCards.add', 'memberCards.redeem']))]);

        $data = $this->snapshotFor('cashier01');

        $this->assertSame([], $data['choronai-customers-v1']);
        $this->assertSame([], $data['choronai-memberCards-v1']);
    }

    public function test_a_owner_still_reads_every_branch(): void
    {
        $this->saleIn('MAIN', 'SALE/MAIN/1');
        $this->saleIn('CEN', 'SALE/CEN/1');

        $references = array_column($this->snapshotFor('admin021')['choronai-sales-v1'], 'reference');
        sort($references);
        $this->assertSame(['SALE/CEN/1', 'SALE/MAIN/1'], $references);
    }

    public function test_branch_staff_only_receives_stock_for_their_own_warehouses(): void
    {
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $sale->update(['permissions' => [...$sale->permissions, 'sales.view', 'sales.registers']]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);

        $product = collect($this->snapshotFor('cashier01')['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001');
        $locations = $product['stockByLocation'];
        $this->assertCount(1, $locations);
        $key = array_key_first($locations);
        [, $warehouseId] = json_decode($key, true);
        $this->assertSame($this->warehouse('CEN')->id, $warehouseId);
        $this->assertSame(30.0, (float) $locations[$key]);
        $this->assertSame([$this->warehouse('CEN')->id], array_keys($product['stock']));
        $this->assertSame(30.0, (float) $product['quantity']);
        $this->assertSame(30.0, (float) $product['stock'][$this->warehouse('CEN')->id]);

        $this->app['auth']->forgetGuards();
        $ownerProduct = collect($this->snapshotFor('admin021')['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001');
        $this->assertCount(2, $ownerProduct['stockByLocation']);
    }
}
