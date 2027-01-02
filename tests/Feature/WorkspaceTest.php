<?php

namespace Tests\Feature;

use App\Models\AreaCatalog;
use App\Models\Branch;
use App\Models\MemberCard;
use App\Models\ProductReward;
use App\Models\Register;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\StockService;
use App\Services\WorkspaceSnapshotCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The Next.js frontend reads every collection with GET /frontend/workspace
 * and sends whole changed collections back with POST /frontend/workspace.
 * These tests send rows shaped like the frontend forms create them.
 */
class WorkspaceTest extends ApiTestCase
{
    private function snapshot(): array
    {
        return $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
    }

    /** Applies $change to one collection and commits it like the browser does. */
    private function commit(string $key, callable $change, int $status = 200): array
    {
        $snapshot = $this->snapshot();
        $rows = $change($snapshot['data'][$key]);
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'changes' => [$key => $rows],
        ]);
        $response->assertStatus($status);

        return $response->json() ?? [];
    }

    public function test_snapshot_has_the_frontend_collections(): void
    {
        $this->actingAsUser('admin021');
        $data = $this->snapshot()['data'];
        foreach (['choronai-next-catalog-v1', 'choronai-customers-v1', 'choronai-branches-v1', 'choronai-warehouses-v1',
            'choronai-sales-v1', 'choronai-stockReceives-v1', 'choronai-adjustments-v1', 'choronai-users-v1',
            'choronai-system-settings-v1', 'choronai-pos-settings-v1', 'choronai-permissions-v1'] as $key) {
            $this->assertArrayHasKey($key, $data, $key);
        }
        $beef = collect($data['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001');
        $this->assertNotEmpty($beef['stockByLocation']);
    }

    public function test_poll_with_current_revision_is_unchanged(): void
    {
        $this->actingAsUser('admin021');
        $revision = $this->snapshot()['revision'];
        $this->getJson("/api/v1/frontend/workspace?revision={$revision}")->assertOk()
            ->assertJson(['unchanged' => true, 'revision' => $revision])->assertJsonMissingPath('data');

        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => (string) Str::uuid(), 'name' => 'Sokha', 'phone' => '011 222 333', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $fresh = $this->getJson("/api/v1/frontend/workspace?revision={$revision}")->assertOk()->json();
        $this->assertArrayNotHasKey('unchanged', $fresh);
        $this->assertSame($revision + 1, $fresh['revision']);
        $this->assertContains('Sokha', array_column($fresh['data']['choronai-customers-v1'], 'name'));
    }

    public function test_a_cached_snapshot_is_caught_up_by_the_change_log(): void
    {
        $this->actingAsUser('admin021');
        $first = $this->snapshot();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => (string) Str::uuid(), 'name' => 'Cached base', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $built = $this->snapshot();

        // A row rewritten behind the API (no revision bump, no change-log row)
        // stays hidden: the base really was served from the cache.
        $row = collect($built['data']['choronai-customers-v1'])->firstWhere('name', 'Cached base');
        DB::table('customers')->where('id', $row['id'])->update(['name' => 'Behind the cache']);
        $same = $this->snapshot();
        $this->assertSame($built['revision'], $same['revision']);
        $this->assertSame('Cached base', collect($same['data']['choronai-customers-v1'])->firstWhere('id', $row['id'])['name']);

        // A save bumps the revision; the cached base is replayed forward, so
        // the read still answers the current revision and current rows.
        $added = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $added, 'name' => 'After the cache', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $caught = $this->snapshot();
        $this->assertSame($built['revision'] + 1, $caught['revision']);
        $this->assertNotNull(collect($caught['data']['choronai-customers-v1'])->firstWhere('id', $added));
    }

    public function test_stale_full_snapshot_is_pre_rendered_gzip_and_catches_up_by_since(): void
    {
        $this->actingAsUser('admin021');
        $first = $this->snapshot();
        $raw = $this->get('/api/v1/frontend/workspace?stale=1')->assertOk();
        $raw->assertHeader('X-Choronai-Encoding', 'gzip');
        $this->assertNull($raw->headers->get('Content-Encoding'));
        $wire = json_decode(gzdecode($raw->getContent()), true);
        $this->assertSame($first['revision'], $wire['revision']);
        $this->assertSame($first['revision'], (int) $raw->headers->get('X-Workspace-Revision'));
        $this->assertSame($first['revision'], (int) $raw->headers->get('X-Workspace-Current'));

        $customer = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $customer, 'name' => 'Caught up after stale', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $stale = $this->get('/api/v1/frontend/workspace?stale=1')->assertOk();
        $wire = json_decode(gzdecode($stale->getContent()), true);
        $this->assertSame($first['revision'], $wire['revision']);
        $this->assertSame($first['revision'] + 1, (int) $stale->headers->get('X-Workspace-Current'));

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$wire['revision'])->assertOk()->json();
        $this->assertSame($first['revision'] + 1, $delta['revision']);
        $customers = $delta['data']['choronai-customers-v1'] ?? $delta['full']['choronai-customers-v1'] ?? [];
        $this->assertNotNull(collect($customers)->firstWhere('id', $customer));
    }

    public function test_a_removal_is_replayed_into_the_cached_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $customer = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $customer, 'name' => 'Gone soon', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $built = $this->snapshot();
        $this->assertNotNull(collect($built['data']['choronai-customers-v1'])->firstWhere('id', $customer));

        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $built['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [], 'remove' => [$customer]]]],
        ])->assertOk();

        $after = $this->snapshot();
        $this->assertSame($built['revision'] + 1, $after['revision']);
        $this->assertNull(collect($after['data']['choronai-customers-v1'])->firstWhere('id', $customer));
    }

    public function test_a_permission_change_is_not_shadowed_by_the_cached_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $customer = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $customer, 'name' => 'Visible later', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);

        $group = UserGroup::create(['name' => 'scope-test', 'description' => '', 'permissions' => ['products.view']]);
        User::create(['first_name' => 'Scope', 'last_name' => 'Test', 'username' => 'scopetest',
            'email' => 'scope@example.com', 'password' => 'secret123', 'group_id' => $group->id]);
        $this->actingAsUser('scopetest');
        $before = $this->snapshot();
        $this->assertSame([], $before['data']['choronai-customers-v1']);

        // The group gains Customers without a workspace write: the cached
        // snapshot must not keep hiding the collection. Re-authenticate so the
        // request reads the updated group like a fresh login would.
        $group->update(['permissions' => ['products.view', 'customers.view']]);
        $this->actingAsUser('scopetest');
        $after = $this->snapshot();
        $this->assertNotNull(collect($after['data']['choronai-customers-v1'])->firstWhere('id', $customer));
    }

    public function test_a_pruned_change_log_rebuilds_the_cached_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $this->snapshot();
        $customer = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $customer, 'name' => 'Log pruned', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        DB::table('workspace_changes')->delete();

        $fresh = $this->snapshot();
        $this->assertArrayNotHasKey('reset', $fresh);
        $this->assertNotNull(collect($fresh['data']['choronai-customers-v1'])->firstWhere('id', $customer));
    }

    public function test_a_save_can_send_only_the_rows_it_changed(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->snapshot();
        $id = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'],
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'name' => 'Patch only', 'phone' => '010 101 010', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertDatabaseHas('customers', ['id' => $id, 'name' => 'Patch only']);
        // The rows the browser did not touch are still there.
        $this->assertCount(count($snapshot['data']['choronai-customers-v1']) + 1,
            $response->json('data.choronai-customers-v1'));

        // A settings patch keeps the fields it did not send.
        $settings = $this->snapshot()['data']['choronai-system-settings-v1'];
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $this->snapshot()['revision'],
            'ops' => ['choronai-system-settings-v1' => ['fields' => ['siteName' => 'Patched'], 'removed' => []]],
        ])->assertOk();
        $saved = $this->snapshot()['data']['choronai-system-settings-v1'];
        $this->assertSame('Patched', $saved['siteName']);
        $this->assertSame($settings['defaultBranch'] ?? null, $saved['defaultBranch'] ?? null);
    }

    public function test_suspending_a_sale_from_pos_keeps_the_row_to_resume_later(): void
    {
        $user = $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $warehouse = $this->warehouse('CEN');
        $snapshot = $this->snapshot();
        $id = (string) Str::uuid();

        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'],
            'partial' => true, 'patch' => true,
            'ops' => ['choronai-suspendedSales-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'date' => now()->toIso8601String(), 'customer' => 'Walk-in Customer',
                'warehouse' => $warehouse->name,
                'items' => [[
                    'productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'unit' => 'kg',
                    'quantity' => 1, 'price' => 32000, 'cost' => 25000,
                    'productDiscount' => ['percent' => true, 'value' => 10],
                ]],
                'adjustments' => ['discount' => 0, 'discountPercent' => false, 'taxRate' => 0, 'taxPercent' => true, 'shipping' => 0],
                'productDiscounts' => [$beef->id => ['percent' => true, 'value' => 10]],
                'total' => 28800,
            ]], 'remove' => []]]],
        ])->assertOk();

        // The row keeps the browser's id, so the patch answer returns it instead
        // of telling the browser to remove the row it just added.
        $row = collect($response->json('data.choronai-suspendedSales-v1'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        $this->assertSame('Central branch', $row['warehouse']);
        $this->assertSame('Walk-in Customer', $row['customer']);
        $this->assertNotEmpty($row['date']);
        $this->assertSame(['percent' => true, 'value' => 10], $row['productDiscounts'][$beef->id] ?? null);
        $this->assertNotContains($id, $response->json('removed.choronai-suspendedSales-v1') ?? []);
        $this->assertDatabaseHas('suspended_sales', ['id' => $id, 'warehouse_id' => $warehouse->id, 'total' => 28800, 'created_by' => $user->id]);

        // A reload still lists it, and resuming removes it from the database.
        $reloaded = $this->snapshot();
        $this->assertNotNull(collect($reloaded['data']['choronai-suspendedSales-v1'])->firstWhere('id', $id));

        $deleted = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $reloaded['revision'],
            'partial' => true, 'patch' => true,
            'ops' => ['choronai-suspendedSales-v1' => ['rows' => ['upsert' => [], 'remove' => [$id]]]],
        ])->assertOk();
        // The delete is answered as a row patch, not a full workspace rebuild:
        // rebuilding every collection on the server to confirm one removed
        // suspended sale timed out on a busy shop and wedged the sync queue.
        $this->assertTrue($deleted->json('patch'));
        $this->assertContains($id, $deleted->json('removed.choronai-suspendedSales-v1'));
        $this->assertArrayNotHasKey('choronai-sales-v1', $deleted->json('data') ?? []);
        $this->assertArrayNotHasKey('choronai-sales-v1', $deleted->json('full') ?? []);
        $this->assertDatabaseMissing('suspended_sales', ['id' => $id]);
        $after = $this->snapshot();
        $this->assertNull(collect($after['data']['choronai-suspendedSales-v1'])->firstWhere('id', $id));
    }

    public function test_a_delta_commit_creates_a_sale_from_ops_only(): void
    {
        // Delta sync: the browser sends only the row it added (ops), not the
        // whole sales list. The server rebuilds the collection and runs the
        // same commands, so the sale and its stock move exactly as before.
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $revision = $this->snapshot()['revision'];
        $sale = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $revision,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/OPS/1', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'paid' => 32000, 'paymentMethod' => 'Cash',
                'payments' => [['id' => 'SALE/OPS/1-1', 'method' => 'Cash', 'amount' => 32000]],
            ]], 'remove' => []]]],
        ])->assertStatus(200);
        $this->assertDatabaseHas('sales', ['id' => $sale, 'reference' => 'SALE/OPS/1', 'paid' => 32000]);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_a_commit_without_changes_or_ops_is_rejected(): void
    {
        $this->actingAsUser('admin021');
        $revision = $this->snapshot()['revision'];
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $revision,
        ])->assertStatus(422);
    }

    public function test_snapshot_does_not_query_once_per_document(): void
    {
        $this->actingAsUser('admin021');
        Model::preventLazyLoading();
        try {
            $this->snapshot();
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_customer_added_in_the_browser_is_saved(): void
    {
        $this->actingAsUser('admin021');
        $id = (string) Str::uuid();
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $id, 'name' => 'Dara', 'phone' => '012 345 678', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        $this->assertDatabaseHas('customers', ['id' => $id, 'name' => 'Dara']);
    }

    public function test_branch_keeps_what_it_prints_on_invoices(): void
    {
        $this->actingAsUser('admin021');
        $this->commit('choronai-branches-v1', fn ($rows) => array_map(fn ($row) => [
            ...$row, 'address' => 'St 271', 'prefix' => 'INV8', 'invoiceFooter' => 'Thank you', 'logo' => '/api/backend/images/x.png',
        ], $rows));
        $branch = collect($this->snapshot()['data']['choronai-branches-v1'])->first();
        $this->assertSame('St 271', $branch['address']);
        $this->assertSame('INV8', $branch['prefix']);
        $this->assertSame('Thank you', $branch['invoiceFooter']);
        $this->assertSame('/api/backend/images/x.png', $branch['logo']);
    }

    public function test_stock_receive_and_adjustment_approval_move_stock(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $line = fn ($qty, $extra = []) => ['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef',
            'unit' => 'kg', 'quantity' => $qty, 'price' => 30000, ...$extra];
        $receive = (string) Str::uuid();
        $this->commit('choronai-stockReceives-v1', fn ($rows) => [...$rows, [
            'id' => $receive, 'date' => now()->toIso8601String(), 'reference' => 'SRC/TEST/1', 'branch' => 'Central',
            'warehouse' => 'Central branch', 'items' => [$line(5)], 'status' => 'completed', 'createdBy' => 'admin021',
        ]]);
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'));

        $adjustment = (string) Str::uuid();
        $row = ['id' => $adjustment, 'date' => now()->toIso8601String(), 'reference' => 'QA/TEST/1', 'branch' => 'Central',
            'warehouse' => 'Central branch', 'status' => 'pending',
            'items' => [$line(2, ['type' => 'subtraction', 'reason' => 'spoiled'])]];
        $this->commit('choronai-adjustments-v1', fn ($rows) => [...$rows, $row]);
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'), 'pending adjustments do not move stock');

        $this->commit('choronai-adjustments-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $adjustment ? [...$r, 'status' => 'approved'] : $r)->all());
        $this->assertSame(33.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_stale_edits_and_deletes_of_posted_stock_documents_are_ignored(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $line = fn ($qty, $expiry = null) => ['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef',
            'unit' => 'kg', 'quantity' => $qty, 'price' => 30000, ...($expiry ? ['expiry' => $expiry] : [])];
        $receive = (string) Str::uuid();
        $this->commit('choronai-stockReceives-v1', fn ($rows) => [...$rows, [
            'id' => $receive, 'date' => now()->toIso8601String(), 'reference' => 'SRC/STALE/1', 'branch' => 'Central',
            'warehouse' => 'Central branch', 'status' => 'completed',
            'items' => [$line(2, '2027-01-31'), $line(3, '2027-06-30')],
        ]]);
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'));

        // An old tab still tries to edit and delete the posted receive. The
        // server keeps the row and answers with it, so the tab can put it back
        // instead of wedging its whole sync queue on a 409.
        $edited = $this->commit('choronai-stockReceives-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $receive ? [...$r, 'items' => [$line(9)]] : $r)->all());
        $saved = collect($edited['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive);
        $this->assertNotNull($saved);
        $this->assertCount(2, $saved['items']);
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'));

        $deleted = $this->commit('choronai-stockReceives-v1', fn ($rows) => collect($rows)
            ->reject(fn ($r) => $r['id'] === $receive)->values()->all());
        $this->assertNotNull(collect($deleted['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive));
        $this->assertSame(35.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('stock_documents', ['id' => $receive, 'kind' => 'receive']);

        // A pending adjustment is still editable and deletable as before.
        $adjustment = (string) Str::uuid();
        $row = fn ($qty) => ['id' => $adjustment, 'date' => now()->toIso8601String(), 'reference' => 'QA/PENDING/1',
            'branch' => 'Central', 'warehouse' => 'Central branch', 'status' => 'pending',
            'items' => [$line($qty, '2027-01-31') + ['type' => 'subtraction']]];
        $this->commit('choronai-adjustments-v1', fn ($rows) => [...$rows, $row(1)]);
        $this->commit('choronai-adjustments-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $adjustment ? $row(2) : $r)->all());
        $this->assertDatabaseHas('stock_documents', ['id' => $adjustment, 'status' => 'pending']);
        $this->assertDatabaseHas('stock_document_lines', ['document_id' => $adjustment, 'quantity' => 2]);
        $this->commit('choronai-adjustments-v1', fn ($rows) => collect($rows)
            ->reject(fn ($r) => $r['id'] === $adjustment)->values()->all());
        $this->assertNull(\App\Models\StockDocument::find($adjustment));
    }

    public function test_a_stale_ignored_delete_is_not_announced_as_removed_to_other_tabs(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $receive = (string) Str::uuid();
        $this->commit('choronai-stockReceives-v1', fn ($rows) => [...$rows, [
            'id' => $receive, 'date' => now()->toIso8601String(), 'reference' => 'SRC/STALE/OPS', 'branch' => 'Central',
            'warehouse' => 'Central branch', 'status' => 'completed',
            'items' => [['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'unit' => 'kg',
                'quantity' => 1, 'price' => 30000, 'expiry' => '2027-01-31']],
        ]]);
        $snapshot = $this->snapshot();
        $before = $snapshot['revision'];
        $row = collect($snapshot['data']['choronai-stockReceives-v1'])->firstWhere('id', $receive);

        // A stale tab tries a row-level edit of the posted receive.
        $edited = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-stockReceives-v1' => ['rows' => [
                'upsert' => [['id' => $receive, 'items' => [['productId' => $beef->id, 'quantity' => 99]]]],
                'remove' => [],
            ]]],
        ])->assertOk()->json();
        $editedRow = collect($edited['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive);
        $this->assertSame(1, $editedRow['items'][0]['quantity']);
        $this->assertSame(31.0, $this->stock('MEAT-001', 'CEN'));

        // A stale tab sends a row-level delete for the posted receive.
        $before = $this->snapshot()['revision'];
        $deleted = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-stockReceives-v1' => ['rows' => ['upsert' => [], 'remove' => [$receive]]]],
        ])->assertOk()->json();
        $this->assertNotNull(collect($deleted['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive));
        $this->assertNotContains($receive, $deleted['removed']['choronai-stockReceives-v1'] ?? []);

        // Other open tabs catching up by `since` must keep the row too: the
        // change log names the removal, but the row is still on the server.
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertNotNull(collect($delta['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive));
        $this->assertNotContains($receive, $delta['removed']['choronai-stockReceives-v1'] ?? []);
        $cached = $this->snapshot();
        $this->assertNotNull(collect($cached['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receive));
        $this->assertSame(31.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_workspace_adjustment_moves_only_the_undated_batch_to_a_new_expiry(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $central = $this->warehouse('CEN');
        app(StockService::class)->apply('stock_document', (string) Str::uuid(), 'receive',
            $central->id, [['product_id' => $beef->id, 'quantity' => 10, 'expiry' => '2027-01-31']]);

        $adjustment = (string) Str::uuid();
        $row = ['id' => $adjustment, 'date' => now()->toIso8601String(), 'reference' => 'QA/EXPIRY/1',
            'branch' => 'Central', 'warehouse' => 'Central branch', 'status' => 'approved',
            'items' => [[
                'productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'unit' => 'kg',
                'quantity' => 0, 'price' => 0, 'type' => 'addition', 'expiry' => '2027-02-28',
                'expiryChanged' => true, 'previousExpiry' => null, 'description' => 'Give expiry',
            ]]];
        $result = $this->commit('choronai-adjustments-v1', fn ($rows) => [...$rows, $row]);
        $saved = collect($result['data']['choronai-adjustments-v1'] ?? [])->firstWhere('id', $adjustment);
        $this->assertNotNull($saved);
        $this->assertEquals(30, $saved['items'][0]['currentStock']);
        $this->assertTrue($saved['items'][0]['expiryChanged']);
        $this->assertSame('2027-02-28', $saved['items'][0]['expiry']);

        $lots = app(StockService::class)->remainingLots($beef->id, $central->id);
        $this->assertSame(10.0, $lots['2027-01-31']);
        $this->assertSame(30.0, $lots['2027-02-28']);
        $this->assertArrayNotHasKey('', $lots);
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_stale_revision_is_a_conflict(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->snapshot();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'] + 5,
            'changes' => ['choronai-customers-v1' => $snapshot['data']['choronai-customers-v1']],
        ])->assertStatus(409);
    }

    /** Like a browser commit, but several collections at once (one POS action). */
    private function commitMany(array $changes, int $status = 200): array
    {
        $snapshot = $this->snapshot();
        $payload = [];
        foreach ($changes as $key => $change) {
            $payload[$key] = $change($snapshot['data'][$key]);
        }
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'changes' => $payload,
        ]);
        $response->assertStatus($status);

        return $response->json() ?? [];
    }

    public function test_pos_shift_sale_with_split_payment_and_close(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $register = (string) Str::uuid();
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, [
            'id' => $register, 'username' => 'admin021', 'openedAt' => now()->toIso8601String(), 'status' => 'open',
            'warehouse' => 'Central branch', 'branch' => 'Central', 'cashInHand' => 40000, 'openNote' => '',
        ]]);
        $this->assertDatabaseHas('registers', ['id' => $register, 'status' => 'open']);

        $sale = (string) Str::uuid();
        $result = $this->commitMany([
            'choronai-sales-v1' => fn ($rows) => [...$rows, [
                'id' => $sale, 'date' => now()->toIso8601String(), 'reference' => 'SALE/TEST/1', 'branch' => 'Central',
                'warehouse' => 'Central branch', 'customer' => 'Walk-in Customer',
                'items' => [['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'unit' => 'kg',
                    'quantity' => 2, 'price' => 32000, 'productDiscount' => 0]],
                'total' => 64000, 'orderTax' => 0, 'discount' => 0, 'shipping' => 0, 'grandTotal' => 64000,
                'paid' => 64000, 'returned' => 0, 'balance' => 0, 'paymentStatus' => 'paid', 'status' => 'completed',
                'note' => '', 'createdBy' => 'admin021', 'paymentMethod' => 'Mixed', 'registerId' => $register,
                'payments' => [
                    ['id' => 'SALE/TEST/1-1', 'method' => 'ABA / KHQR', 'amount' => 40000],
                    ['id' => 'SALE/TEST/1-2', 'method' => 'Cash', 'amount' => 24000],
                ],
            ]],
            // The browser also lowers its own copy of the stock; Laravel ignores that.
            'choronai-next-catalog-v1' => fn ($rows) => collect($rows)->map(fn ($p) => $p['id'] === $beef->id
                ? [...$p, 'quantity' => ($p['quantity'] ?? 0) - 2] : $p)->all(),
        ]);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('payments', ['sale_id' => $sale, 'method' => 'ABA / KHQR', 'amount' => 40000]);
        $this->assertDatabaseHas('payments', ['sale_id' => $sale, 'method' => 'Cash', 'amount' => 24000]);
        $saved = collect($result['data']['choronai-sales-v1'])->firstWhere('id', $sale);
        $this->assertSame(64000, $saved['grandTotal']);

        $this->commit('choronai-registers-v1', fn ($rows) => collect($rows)->map(fn ($r) => $r['id'] === $register
            ? [...$r, 'status' => 'closed', 'closedAt' => now()->toIso8601String(), 'countedTotal' => 64000,
                'countedUsd' => 0, 'cardSlips' => 0, 'note' => ''] : $r)->all());
        $this->assertDatabaseHas('registers', ['id' => $register, 'status' => 'closed']);
        // A "Mixed" sale is counted per payment: cash 24,000 enters expected cash.
        $closed = Register::findOrFail($register);
        $this->assertSame(64000, (int) $closed->expected_cash);
        $this->assertSame(24000, (int) $closed->closing_summary['by_method']['Cash']);
        $this->assertSame(40000, (int) $closed->closing_summary['by_method']['ABA / KHQR']);
    }

    public function test_credit_sale_is_not_yet_paid(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/2', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 0, 'paymentMethod' => 'Not yet paid', 'payments' => [],
        ]]);
        $this->assertDatabaseHas('sales', ['id' => $sale, 'paid' => 0, 'payment_status' => 'due']);
        $this->assertDatabaseMissing('payments', ['sale_id' => $sale]);
    }

    public function test_a_fractional_percentage_discount_is_rounded_and_saved(): void
    {
        // A percentage discount can work out fractional (e.g. 3.757% of 64000 =
        // 2404.48). The browser used to send it as-is and the sale was stuck in
        // "pending" with "The discount field must be an integer."
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/3', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
            'discount' => 2404.48, 'orderTax' => 0.0, 'shipping' => 0,
            'paid' => 61596, 'paymentMethod' => 'Cash',
            'payments' => [['id' => 'SALE/TEST/3-1', 'method' => 'Cash', 'amount' => 61596]],
        ]], 200);
        // Rounded to a whole riel, and the sale is no longer stuck.
        $this->assertDatabaseHas('sales', ['id' => $sale, 'discount' => 2404]);
    }

    public function test_a_paid_sale_can_have_its_payment_method_corrected(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);

        $sale = (string) Str::uuid();
        $result = $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/PAY', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 32000, 'paymentMethod' => 'Cash',
            'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
        ]]);
        $this->assertDatabaseHas('payments', ['sale_id' => $sale, 'method' => 'Cash', 'amount' => 32000]);

        // The backend assigns the real payment id; the browser edits that row.
        $saved = collect($result['data']['choronai-sales-v1'])->firstWhere('id', $sale);
        $paymentId = $saved['payments'][0]['id'];

        // Sales → View Payments: Cash → QR. The amount is untouched.
        $this->commit('choronai-sales-v1', fn ($rows) => collect($rows)->map(fn ($r) => $r['id'] === $sale
            ? [...$r, 'paymentMethod' => 'ABA / KHQR',
                'payments' => [['id' => $paymentId, 'method' => 'ABA / KHQR', 'amount' => 32000]]] : $r)->values()->all());

        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'sale_id' => $sale, 'method' => 'ABA / KHQR', 'amount' => 32000]);
        $this->assertDatabaseHas('sales', ['id' => $sale, 'payment_method' => 'ABA / KHQR']);
    }

    public function test_a_cashier_cannot_change_another_users_sale_payment(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $result = $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/OWN', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 32000, 'paymentMethod' => 'Cash',
            'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
        ]]);
        $paymentId = collect($result['data']['choronai-sales-v1'])->firstWhere('id', $sale)['payments'][0]['id'];

        // A cashier may not touch a sale they did not create.
        $this->actingAsUser('cashier01');
        $this->patchJson("/api/v1/sales/{$sale}/payments/{$paymentId}", ['method' => 'ABA / KHQR'])
            ->assertStatus(403);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'method' => 'Cash']);
    }

    public function test_an_admin_can_remove_a_paid_or_unpaid_sale_from_the_browser(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);

        // A paid sale can now be removed by an admin; its stock goes back.
        $paid = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $paid, 'reference' => 'SALE/TEST/PAID', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 32000, 'paymentMethod' => 'Cash', 'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
        ]]);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->commit('choronai-sales-v1', fn ($rows) => collect($rows)->reject(fn ($r) => $r['id'] === $paid)->values()->all());
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertNull(Sale::find($paid));

        // An unpaid sale can be removed too; its stock goes back.
        $unpaid = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $unpaid, 'reference' => 'SALE/TEST/CREDIT', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
            'paid' => 0, 'paymentMethod' => 'Not yet paid', 'payments' => [],
        ]]);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));
        $this->commit('choronai-sales-v1', fn ($rows) => collect($rows)->reject(fn ($r) => $r['id'] === $unpaid)->values()->all());
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertNull(Sale::find($unpaid));
    }

    public function test_owner_accepting_a_pending_transfer_completes_it_in_one_step(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $issue = (string) Str::uuid();
        $this->commit('choronai-stockIssues-v1', fn ($rows) => [...$rows, [
            'id' => $issue, 'date' => now()->toIso8601String(), 'reference' => 'SIS/TEST/1', 'branch' => 'Central',
            'warehouse' => 'Main warehouse', 'toBranch' => 'Central', 'toWarehouse' => 'Central branch', 'status' => 'pending',
            'items' => [['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'quantity' => 10, 'price' => 25000]],
        ]]);
        $this->assertSame(70.0, $this->stock('MEAT-001', 'MAIN'), 'pending issues do not move stock');

        // The owner (all branches) can receive at the destination, so accepting
        // deducts the sending warehouse and takes it into the destination at once.
        $this->commit('choronai-stockIssues-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $issue ? [...$r, 'status' => 'received', 'stockApplied' => true] : $r)->all());
        $this->assertSame(60.0, $this->stock('MEAT-001', 'MAIN'));
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('stock_documents', ['id' => $issue, 'status' => 'received']);
        $this->assertDatabaseHas('stock_documents', ['transfer_id' => $issue, 'kind' => 'receive']);
    }

    public function test_receiving_branch_accepts_a_transfer_in_one_step_from_the_browser(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $issue = (string) Str::uuid();
        $this->commit('choronai-stockIssues-v1', fn ($rows) => [...$rows, [
            'id' => $issue, 'date' => now()->toIso8601String(), 'reference' => 'SIS/TEST/ONE', 'branch' => 'Central',
            'warehouse' => 'Main warehouse', 'toBranch' => 'Central', 'toWarehouse' => 'Central branch', 'status' => 'pending',
            'items' => [['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'quantity' => 10, 'price' => 25000]],
        ]]);

        // A Central-branch stock manager who cannot use the Main warehouse
        // accepts the incoming transfer: the browser marks it "received".
        $group = UserGroup::create(['name' => 'branch-stock', 'description' => 'Branch Stock',
            'permissions' => ['stock.view', 'stock.approve', 'stock.receive']]);
        User::create(['first_name' => 'Branch', 'last_name' => 'Manager', 'username' => 'branchmgr',
            'email' => 'branch@example.com', 'password' => 'secret123', 'group_id' => $group->id]);
        User::where('username', 'branchmgr')->update(['branch' => 'Central']);
        $this->actingAsUser('branchmgr');

        $this->commit('choronai-stockIssues-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $issue ? [...$r, 'status' => 'received', 'stockApplied' => true] : $r)->all());

        $this->assertSame(60.0, $this->stock('MEAT-001', 'MAIN'));
        $this->assertSame(40.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('stock_documents', ['id' => $issue, 'status' => 'received']);
        $this->assertDatabaseHas('stock_documents', ['transfer_id' => $issue, 'kind' => 'receive']);
    }

    public function test_short_transfer_reported_from_the_browser(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $issue = (string) Str::uuid();
        $this->commit('choronai-stockIssues-v1', fn ($rows) => [...$rows, [
            'id' => $issue, 'date' => now()->toIso8601String(), 'reference' => 'SIS/TEST/3', 'branch' => 'Central',
            'warehouse' => 'Main warehouse', 'toBranch' => 'Central', 'toWarehouse' => 'Central branch', 'status' => 'accepted',
            'items' => [['productId' => $beef->id, 'quantity' => 6, 'price' => 25000]],
        ]]);
        $this->assertSame(64.0, $this->stock('MEAT-001', 'MAIN'));

        $this->commitMany([
            'choronai-stockReceives-v1' => fn ($rows) => [...$rows, [
                'id' => (string) Str::uuid(), 'shortOf' => $issue, 'date' => now()->toIso8601String(),
                'branch' => 'Central', 'warehouse' => 'Main warehouse', 'note' => 'Arrived empty',
                'items' => [['productId' => $beef->id, 'quantity' => 6, 'price' => 25000]],
            ]],
            'choronai-stockIssues-v1' => fn ($rows) => collect($rows)
                ->map(fn ($r) => $r['id'] === $issue ? [...$r, 'status' => 'short_received'] : $r)->all(),
        ]);
        $this->assertSame(70.0, $this->stock('MEAT-001', 'MAIN'));
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('stock_documents', ['id' => $issue, 'status' => 'short_received']);
        $this->assertDatabaseHas('stock_documents', ['short_of' => $issue, 'kind' => 'receive', 'note' => 'Arrived empty']);
    }

    public function test_rejected_issue_and_cashier_limits(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $issue = (string) Str::uuid();
        $row = ['id' => $issue, 'reference' => 'SIS/TEST/2', 'warehouse' => 'Central branch', 'status' => 'pending',
            'items' => [['productId' => $beef->id, 'quantity' => 3, 'price' => 0]]];
        $this->commit('choronai-stockIssues-v1', fn ($rows) => [...$rows, $row]);
        $this->commit('choronai-stockIssues-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $issue ? [...$r, 'status' => 'rejected'] : $r)->all());
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('stock_documents', ['id' => $issue, 'status' => 'rejected']);

        // A cashier cannot change products through the workspace either.
        $this->actingAsUser('cashier01');
        $this->commit('choronai-next-catalog-v1', fn ($rows) => collect($rows)
            ->map(fn ($p) => $p['id'] === $beef->id ? [...$p, 'price' => 1] : $p)->all(), 403);
        $this->assertSame(32000, (int) $this->product('MEAT-001')->price);
    }

    public function test_product_and_settings_changes_are_saved(): void
    {
        $this->actingAsUser('admin021');
        $id = (string) Str::uuid();
        $this->commit('choronai-next-catalog-v1', fn ($rows) => [...$rows, [
            'id' => $id, 'sku' => 'MEAT-009', 'name' => 'Salmon set', 'type' => 'standard', 'category' => 'fish',
            'unit' => 'kg', 'price' => 66000, 'cost' => 50000, 'alertQuantity' => 2,
            'image' => '/api/backend/images/products/95715441-e220-4bfd-a759-084d8fac8c54.jpg', 'gallery' => [],
            'quantity' => 0, 'stockByLocation' => [],
        ]]);
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => 'MEAT-009', 'price' => 66000]);

        $this->commit('choronai-next-catalog-v1', fn ($rows) => collect($rows)
            ->map(fn ($p) => $p['id'] === $id ? [...$p, 'price' => 70000] : $p)->all());
        $this->assertDatabaseHas('products', ['id' => $id, 'price' => 70000]);
        $this->assertDatabaseHas('price_changes', ['product_id' => $id, 'new_price' => 70000]);

        $this->commit('choronai-system-settings-v1', fn ($settings) => [...$settings, 'siteName' => 'Choronai Test']);
        $this->assertSame('Choronai Test', $this->snapshot()['data']['choronai-system-settings-v1']['siteName']);
    }

    public function test_opening_stock_on_add_product_creates_an_approved_adjustment(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $snapshot = $this->snapshot();
        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'sku' => 'MEAT-010', 'name' => 'Opening stock beef', 'type' => 'standard', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 11000, 'cost' => 9000, 'alertQuantity' => 2,
            'image' => '', 'gallery' => [], 'quantity' => 4.5, 'stockByLocation' => [],
        ];

        // Modern browser sends row patches and expects side rows back so its
        // cached adjustments list shows the opening document without a reload.
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [$row], 'remove' => []]]],
        ])->assertOk();

        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => 'MEAT-010']);
        $this->assertSame(4.5, $this->stock('MEAT-010', 'CEN'));
        $this->assertSame(0.0, $this->stock('MEAT-010', 'MAIN'));
        $document = DB::table('stock_documents')->where('kind', 'adjustment')->where('note', 'Opening stock')->first();
        $this->assertNotNull($document);
        $this->assertSame('approved', $document->status);
        $this->assertSame($this->warehouse('CEN')->id, $document->warehouse_id);
        $this->assertDatabaseHas('stock_document_lines', ['document_id' => $document->id, 'product_id' => $id, 'type' => 'addition', 'quantity' => 4.5]);
        $adjustments = $response->json('data')['choronai-adjustments-v1'] ?? [];
        $this->assertNotNull(collect($adjustments)->firstWhere('id', $document->id));

        // A zero opening stock creates only the product, no stock document.
        $plain = (string) Str::uuid();
        $this->commit('choronai-next-catalog-v1', fn ($rows) => [...$rows, [
            ...$row, 'id' => $plain, 'sku' => 'MEAT-011', 'name' => 'No opening stock beef', 'quantity' => 0,
        ]]);
        $this->assertDatabaseHas('products', ['id' => $plain, 'sku' => 'MEAT-011']);
        $this->assertDatabaseMissing('stock_document_lines', ['product_id' => $plain]);
    }

    public function test_opening_stock_needs_stock_approval_permission(): void
    {
        $group = UserGroup::create(['name' => 'catalog-only', 'description' => 'Catalog only', 'permissions' => ['products.view', 'products.add']]);
        User::where('username', 'cashier01')->update(['group_id' => $group->id]);
        $this->actingAsUser('cashier01');
        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'sku' => 'MEAT-012', 'name' => 'Blocked opening stock', 'type' => 'standard', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 11000, 'cost' => 9000, 'alertQuantity' => 2,
            'image' => '', 'gallery' => [], 'quantity' => 5, 'stockByLocation' => [],
        ];
        $this->commit('choronai-next-catalog-v1', fn ($rows) => [...$rows, $row], 403);
        $this->assertDatabaseMissing('products', ['id' => $id]);
        $this->assertDatabaseMissing('stock_document_lines', ['product_id' => $id]);

        // Without opening stock the same product and permission still work.
        $this->commit('choronai-next-catalog-v1', fn ($rows) => [...$rows, [...$row, 'quantity' => 0]]);
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => 'MEAT-012']);
        $this->assertDatabaseMissing('stock_document_lines', ['product_id' => $id]);
    }

    public function test_user_created_in_the_browser_can_sign_in(): void
    {
        $this->actingAsUser('admin021');
        $id = (string) Str::uuid();
        // Even if an old browser sends a password inside the collection, the
        // workspace commit ignores it; the account is created without one.
        $result = $this->commit('choronai-users-v1', fn ($rows) => [...$rows, [
            'id' => $id, 'firstName' => 'Srey', 'lastName' => 'Mom', 'username' => 'sreymom', 'email' => '',
            'phone' => '', 'gender' => 'Female', 'group' => 'Sale', 'branch' => 'Central', 'status' => 'active',
            'password' => 'secret123',
        ]]);
        $user = collect($result['data']['choronai-users-v1'])->firstWhere('id', $id);
        $this->assertSame('Central', $user['branch']);
        $this->assertArrayNotHasKey('password', $user, 'the password never comes back');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'sreymom', 'password' => 'secret123'])->assertStatus(422);

        // The form then sets the password through its own endpoint.
        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/users/{$id}/password", ['password' => 'secret123'])->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'sreymom', 'password' => 'secret123'])->assertOk();
    }

    public function test_later_payment_on_a_credit_sale(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/3', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 0, 'paymentMethod' => 'Not yet paid', 'payments' => [],
        ]]);

        // Sales → Add Payment: the browser appends a payment and raises `paid`.
        $result = $this->commit('choronai-sales-v1', fn ($rows) => collect($rows)->map(fn ($r) => $r['id'] === $sale
            ? [...$r, 'paid' => 20000, 'paymentStatus' => 'partial',
                'payments' => [...$r['payments'], ['id' => (string) Str::uuid(), 'method' => 'ABA / KHQR', 'amount' => 20000]]]
            : $r)->all());
        $this->assertDatabaseHas('sales', ['id' => $sale, 'paid' => 20000, 'payment_status' => 'partial']);
        $saved = collect($result['data']['choronai-sales-v1'])->firstWhere('id', $sale);
        $this->assertCount(1, $saved['payments']);
    }

    public function test_a_sale_save_answers_with_only_the_touched_collections(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);

        $sale = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $this->snapshot()['revision'], 'partial' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/TEST/PARTIAL', 'date' => now()->toIso8601String(),
                'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'paid' => 32000, 'paymentMethod' => 'Cash',
                'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
            ]], 'remove' => []]]],
        ])->assertOk();

        // A POS sale rebuilds the sale and what it can move — not all ~20
        // collections (that made every save wait for the whole workspace).
        $this->assertTrue($response->json('partial'));
        $data = $response->json('data');
        foreach (['choronai-sales-v1', 'choronai-memberCards-v1', 'choronai-customers-v1', 'choronai-rewardLedger-v1'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
        $this->assertArrayNotHasKey('choronai-stockReceives-v1', $data);
        $this->assertArrayNotHasKey('choronai-system-settings-v1', $data);
        $this->assertSame(32000, collect($data['choronai-sales-v1'])->firstWhere('id', $sale)['grandTotal']);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));

        // A deleted sale is answered like a saved one — the id it removed and
        // what the deletion moved — instead of rebuilding the whole history
        // for the deleting tab.
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $response->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [], 'remove' => [$sale]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertSame([$sale], $removed->json('removed.choronai-sales-v1'));
        $this->assertEmpty($removed->json('data.choronai-sales-v1') ?? []);
        // A sale with no card or customer moves no side rows, and the rest of
        // their collections stay untouched.
        $this->assertSame([], $removed->json('full'));
        $this->assertArrayNotHasKey('choronai-memberCards-v1', $removed->json('full'));
        $this->assertArrayNotHasKey('choronai-customers-v1', $removed->json('full'));
        $this->assertArrayNotHasKey('choronai-system-settings-v1', $removed->json('data'));
        $this->assertSoftDeleted('sales', ['id' => $sale]);
    }

    public function test_deleting_a_customer_answers_with_a_row_patch(): void
    {
        $this->actingAsUser('admin021');
        $customer = (string) Str::uuid();
        $added = $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => $customer, 'name' => 'Delete Me', 'phone' => '', 'points' => 0,
        ]]);
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $added['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [], 'remove' => [$customer]]]],
        ])->assertOk();

        // A plain delete is answered like a saved row: the id it removed and
        // only what the service moved, not every collection in the workspace.
        $this->assertTrue($removed->json('patch'));
        $this->assertSame([$customer], $removed->json('removed.choronai-customers-v1'));
        $this->assertSame([], $removed->json('full'));
        $this->assertArrayNotHasKey('choronai-system-settings-v1', $removed->json('data'));
        $this->assertDatabaseMissing('customers', ['id' => $customer]);
    }

    public function test_deleting_a_product_answers_with_a_row_patch(): void
    {
        $this->actingAsUser('admin021');
        $id = (string) Str::uuid();
        $this->commit('choronai-next-catalog-v1', fn ($rows) => [...$rows, [
            'id' => $id, 'sku' => 'DEL-001', 'name' => 'Delete product', 'type' => 'standard', 'category' => 'Meat',
            'unit' => 'kg', 'price' => 10000, 'cost' => 8000, 'alertQuantity' => 1,
            'image' => '', 'gallery' => [], 'quantity' => 0, 'stockByLocation' => [],
        ]]);
        $before = $this->snapshot();
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [], 'remove' => [$id]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertContains($id, $removed->json('removed.choronai-next-catalog-v1'));
        $this->assertSame([], $removed->json('full'));
        $this->assertSoftDeleted('products', ['id' => $id]);

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$before['revision'])->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertContains($id, $delta['removed']['choronai-next-catalog-v1']);
    }

    public function test_deleting_a_branch_removes_its_area_catalog_in_patch_and_delta(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $area = Branch::create(['name' => 'Kandal Area', 'kind' => 'area', 'area_type' => 'province']);
        $this->putJson("/api/v1/catalog/areas/{$area->id}", [
            'categories' => ['Meat'],
            'items' => [['productId' => $beef->id, 'price' => 33000]],
        ])->assertOk();
        $snapshot = $this->snapshot();
        $before = $snapshot['revision'];
        $catalog = collect($snapshot['data']['choronai-areaCatalogs-v1'])->firstWhere('branchId', $area->id);
        $this->assertNotNull($catalog);

        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-branches-v1' => ['rows' => ['upsert' => [], 'remove' => [$area->id]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertContains($area->id, $removed->json('removed.choronai-branches-v1'));
        $this->assertContains($catalog['id'], $removed->json('removed.choronai-areaCatalogs-v1'));
        $this->assertSame([], $removed->json('full'));
        $this->assertDatabaseMissing('branches', ['id' => $area->id]);
        $this->assertDatabaseMissing('area_catalogs', ['id' => $catalog['id']]);

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertContains($catalog['id'], $delta['removed']['choronai-areaCatalogs-v1']);
    }

    public function test_deleting_a_user_group_returns_the_new_permissions_map_without_a_reset(): void
    {
        $this->actingAsUser('admin021');
        $group = UserGroup::create(['name' => 'Temp Group', 'permissions' => ['products.view']]);
        $snapshot = $this->snapshot();
        $this->assertArrayHasKey($group->id, $snapshot['data']['choronai-permissions-v1']);
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-userGroups-v1' => ['rows' => ['upsert' => [], 'remove' => [$group->id]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertContains($group->id, $removed->json('removed.choronai-userGroups-v1'));
        $this->assertArrayHasKey('choronai-permissions-v1', $removed->json('full'));
        $this->assertArrayNotHasKey($group->id, $removed->json('full.choronai-permissions-v1') ?? []);
        $this->assertDatabaseMissing('user_groups', ['id' => $group->id]);

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$snapshot['revision'])->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertContains($group->id, $delta['removed']['choronai-userGroups-v1']);
    }

    public function test_deleting_a_pending_adjustment_answers_with_a_row_patch(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $adjustment = (string) Str::uuid();
        $line = ['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'unit' => 'kg',
            'quantity' => 1, 'price' => 30000, 'type' => 'subtraction', 'reason' => 'spoiled'];
        $this->commit('choronai-adjustments-v1', fn ($rows) => [...$rows, [
            'id' => $adjustment, 'date' => now()->toIso8601String(), 'reference' => 'QA/PATCH/1', 'branch' => 'Central',
            'warehouse' => 'Central branch', 'status' => 'pending', 'items' => [$line],
        ]]);
        $before = $this->snapshot()['revision'];
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-adjustments-v1' => ['rows' => ['upsert' => [], 'remove' => [$adjustment]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertContains($adjustment, $removed->json('removed.choronai-adjustments-v1'));
        $this->assertSame([], $removed->json('full'));
        $this->assertNull(\App\Models\StockDocument::find($adjustment));

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertContains($adjustment, $delta['removed']['choronai-adjustments-v1']);
    }

    public function test_direct_frontend_writes_send_deltas_instead_of_a_reset(): void
    {
        $this->actingAsUser('admin021');
        $groupId = User::where('username', 'cashier01')->value('group_id');

        // Account form: POST /users then PATCH /users/{id}.
        $before = $this->snapshot()['revision'];
        $id = $this->postJson('/api/v1/users', [
            'firstName' => 'Direct', 'lastName' => 'User', 'username' => 'directuser',
            'groupId' => $groupId, 'branch' => 'Central', 'status' => 'active',
        ])->assertCreated()->json('id');
        $this->patchJson("/api/v1/users/{$id}", ['lastName' => 'Edited'])->assertOk();
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertSame([], $delta['full']);
        $row = collect($delta['data']['choronai-users-v1'] ?? [])->firstWhere('id', $id);
        $this->assertNotNull($row);
        $this->assertSame('Edited', $row['lastName']);

        // Settings → POS PIN save.
        $before = $this->snapshot()['revision'];
        $this->putJson('/api/v1/settings/pos', ['pinCode' => '4321'])->assertOk()->assertJsonPath('hasPin', true);
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertArrayHasKey('choronai-pos-settings-v1', $delta['full']);

        // Settings → System logo.
        $before = $this->snapshot()['revision'];
        $this->putJson('/api/v1/settings/system', ['logo' => 'https://example.test/logo.png'])->assertOk();
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertArrayHasKey('choronai-logo-v1', $delta['full']);
        $this->assertArrayHasKey('choronai-system-settings-v1', $delta['full']);

        // Sales → Mark review.
        $this->openRegister();
        $sale = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        Sale::where('id', $sale)->update(['needs_review' => true]);
        $before = $this->snapshot()['revision'];
        $this->postJson("/api/v1/sales/{$sale}/review")->assertOk();
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertArrayNotHasKey('reset', $delta);
        $this->assertSame([], $delta['full']);
        $this->assertSame($sale, $delta['data']['choronai-sales-v1'][0]['id'] ?? null);

        // Fixing a batch expiry moves two lots with net zero stock and does not
        // touch any workspace collection, so it must not bump the revision.
        $beef = $this->product('MEAT-001');
        $cen = $this->warehouse('CEN');
        $stock = $this->stock('MEAT-001', 'CEN');
        $before = $this->snapshot()['revision'];
        $this->postJson("/api/v1/products/{$beef->id}/stock-lots", [
            'warehouseId' => $cen->id, 'expiry' => null, 'newExpiry' => '2027-01-31',
        ])->assertOk();
        $this->assertSame($before, $this->snapshot()['revision']);
        $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()
            ->assertJson(['unchanged' => true]);
        $this->assertSame($stock, $this->stock('MEAT-001', 'CEN'));
    }

    public function test_a_patched_save_answers_with_only_the_rows_it_wrote(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);

        $sale = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $this->snapshot()['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/TEST/PATCH', 'date' => now()->toIso8601String(),
                'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'paid' => 32000, 'paymentMethod' => 'Cash',
                'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
            ]], 'remove' => []]]],
        ])->assertOk();

        // Only the written row goes back; the browser merges it by id instead
        // of replacing (and re-reading) the shop's whole sales history.
        $this->assertTrue($response->json('patch'));
        $this->assertCount(1, $response->json('data.choronai-sales-v1'));
        $this->assertSame($sale, $response->json('data.choronai-sales-v1.0.id'));
        $this->assertSame([], $response->json('removed.choronai-sales-v1'));
        // This sale has no card or customer, so those collections are not
        // rebuilt whole; only the sold product's stock row rides along.
        $this->assertSame([], $response->json('full'));
        $this->assertArrayNotHasKey('choronai-memberCards-v1', $response->json('data'));
        $this->assertArrayNotHasKey('choronai-rewardLedger-v1', $response->json('data'));
        $this->assertSame($beef->id, $response->json('data.choronai-next-catalog-v1.0.id'));
        $this->assertArrayNotHasKey('choronai-stockReceives-v1', $response->json('data'));
        // The sale is stored whole, and a poll still lists it with the rest.
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $listed = $this->snapshot()['data']['choronai-sales-v1'];
        $this->assertCount(1, collect($listed)->where('id', $sale));
        $this->assertSame(32000, collect($listed)->firstWhere('id', $sale)['grandTotal']);
    }

    public function test_a_patched_edit_answers_with_the_changed_row_and_keeps_the_rest(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->snapshot();
        $customer = $snapshot['data']['choronai-customers-v1'][0];
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => [
                'upsert' => [[...$customer, 'name' => 'Renamed by patch']], 'remove' => [],
            ]]],
        ])->assertOk();

        $this->assertTrue($response->json('patch'));
        $this->assertCount(1, $response->json('data.choronai-customers-v1'));
        $this->assertSame('Renamed by patch', $response->json('data.choronai-customers-v1.0.name'));
        $this->assertDatabaseHas('customers', ['id' => $customer['id'], 'name' => 'Renamed by patch']);

        // Settings patches keep their whole value, because merging fields is
        // not a row operation.
        $settings = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $response->json('revision'), 'patch' => true,
            'ops' => ['choronai-system-settings-v1' => ['fields' => ['siteName' => 'Patched'], 'removed' => []]],
        ])->assertOk();
        $this->assertSame('Patched', $settings->json('full.choronai-system-settings-v1.siteName'));
        $this->assertArrayNotHasKey('choronai-system-settings-v1', $settings->json('data'));
    }

    public function test_a_tab_that_does_not_merge_still_gets_the_whole_workspace(): void
    {
        $this->actingAsUser('admin021');
        // An older open tab sends the same patch but does not ask for a
        // partial answer; it must keep receiving every collection.
        $id = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $this->snapshot()['revision'],
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'name' => 'Old tab', 'phone' => '', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();

        $this->assertNull($response->json('partial'));
        $this->assertArrayHasKey('choronai-sales-v1', $response->json('data'));
        $this->assertArrayHasKey('choronai-system-settings-v1', $response->json('data'));
    }

    public function test_the_owner_can_re_cut_a_posted_sale(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);

        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/EDIT', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
            'paid' => 64000, 'paymentMethod' => 'Cash', 'grandTotal' => 64000,
            'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 64000]],
        ]]);
        $this->assertSame(28.0, $this->stock('MEAT-001', 'CEN'));

        // The owner re-cuts it to 3 kg: stock moves to match, the invoice number
        // (reference) and id are kept, and the old line is replaced.
        $this->commit('choronai-sales-v1', fn ($rows) => collect($rows)->map(fn ($r) => $r['id'] === $sale
            ? [...$r, 'items' => [['productId' => $beef->id, 'quantity' => 3, 'price' => 32000]],
                'grandTotal' => 96000, 'total' => 96000] : $r)->values()->all());

        $this->assertSame(27.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertDatabaseHas('sales', ['id' => $sale, 'reference' => 'SALE/TEST/EDIT', 'grand_total' => 96000]);
        $this->assertDatabaseHas('sale_lines', ['document_id' => $sale, 'quantity' => 3]);
        $this->assertDatabaseMissing('sale_lines', ['document_id' => $sale, 'quantity' => 2]);
    }

    public function test_a_non_owner_cannot_re_cut_a_posted_sale(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/NOEDIT', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
            'paid' => 64000, 'paymentMethod' => 'Cash',
            'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 64000]],
        ]]);

        // A cashier may not re-cut a sale (even their own): Return Sale instead.
        $this->actingAsUser('cashier01');
        $this->putJson("/api/v1/sales/{$sale}", [
            'items' => [['product_id' => $beef->id, 'quantity' => 5, 'price' => 32000]],
            'payment' => ['method' => 'Cash', 'tendered_riel' => 64000],
        ])->assertStatus(403);
        $this->assertDatabaseHas('sale_lines', ['document_id' => $sale, 'quantity' => 2]);
    }

    public function test_group_permissions_are_enforced_by_the_server(): void
    {
        // Sale group (seeded): no Payments, no Product Price.
        $this->actingAsUser('admin021');
        $this->openRegister();
        $sale = $this->sell('MEAT-001', 1, ['payment' => ['method' => 'Not yet paid', 'tenderedRiel' => 0]])->assertCreated()->json('id');
        $this->actingAsUser('cashier01');
        $this->postJson("/api/v1/sales/{$sale}/payments", ['method' => 'Cash', 'amount' => 1])->assertForbidden();

        $this->actingAsUser('admin021');
        $group = UserGroup::where('name', 'admin')->first() ?? UserGroup::where('is_owner', false)->first();
        $group->update(['permissions' => ['products.view', 'products.edit']]);
        $user = User::where('username', 'cashier01')->first();
        $user->update(['group_id' => $group->id]);
        $this->actingAsUser('cashier01');
        $beef = $this->product('MEAT-001');
        $this->patchJson("/api/v1/products/{$beef->id}", ['name' => 'Beef'])->assertOk();
        $this->patchJson("/api/v1/products/{$beef->id}", ['price' => 1])->assertForbidden();
        $this->assertSame(32000, (int) $beef->refresh()->price);
    }

    public function test_user_edit_and_delete_from_the_browser(): void
    {
        $this->actingAsUser('admin021');
        $cashier = User::where('username', 'cashier01')->first();

        // Edit: new branch, no password typed (the password stays).
        $this->commit('choronai-users-v1', fn ($rows) => collect($rows)
            ->map(fn ($r) => $r['id'] === $cashier->id ? [...$r, 'branch' => 'Riverside', 'lastName' => 'Two'] : $r)->all());
        $this->assertDatabaseHas('users', ['id' => $cashier->id, 'branch' => 'Riverside', 'last_name' => 'Two']);
        $this->assertTrue(Hash::check('cashier123', $cashier->refresh()->password));

        // Delete: the row is kept for old sales but leaves the list.
        $result = $this->commit('choronai-users-v1', fn ($rows) => collect($rows)
            ->reject(fn ($r) => $r['id'] === $cashier->id)->values()->all());
        $this->assertNull(collect($result['data']['choronai-users-v1'])->firstWhere('id', $cashier->id));
        $this->assertDatabaseHas('users', ['id' => $cashier->id, 'status' => 'inactive']);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])->assertStatus(422);
    }

    public function test_a_long_change_log_is_replayed_in_batches_instead_of_a_full_reset(): void
    {
        $this->actingAsUser('admin021');
        $baseline = $this->snapshot();
        $revision = $baseline['revision'];
        $customerId = (string) $baseline['data']['choronai-customers-v1'][0]['id'];
        $entries = [];
        for ($i = 1; $i <= 3000; $i++) {
            $entries[] = [
                'revision' => $revision + $i, 'collection' => 'choronai-customers-v1',
                'row_id' => $customerId, 'op' => 'upsert', 'created_at' => now(),
            ];
        }
        foreach (array_chunk($entries, 500) as $chunk) {
            DB::table('workspace_changes')->insert($chunk);
        }
        DB::table('workspace_revisions')->where('id', 1)->update(['revision' => $revision + 3000]);

        $added = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $revision + 3000, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $added, 'name' => 'After the long log', 'phone' => '', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();

        $first = $this->getJson("/api/v1/frontend/workspace?since={$revision}")->assertOk()->json();
        $this->assertTrue($first['delta'] ?? false);
        $this->assertTrue($first['more'] ?? false);
        $this->assertSame($revision + 3000, $first['revision']);
        $this->assertFalse($first['reset'] ?? false);
        $this->assertNotContains($added, array_column($first['data']['choronai-customers-v1'] ?? [], 'id'));

        $second = $this->getJson('/api/v1/frontend/workspace?since='.$first['revision'])->assertOk()->json();
        $this->assertTrue($second['delta'] ?? false);
        $this->assertArrayNotHasKey('more', $second);
        $this->assertSame($revision + 3001, $second['revision']);
        $merged = [...($first['data']['choronai-customers-v1'] ?? []), ...($second['data']['choronai-customers-v1'] ?? [])];
        $this->assertContains($added, array_column($merged, 'id'));
    }

    public function test_a_very_long_change_log_resets_to_a_fresh_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $baseline = $this->snapshot();
        $revision = $baseline['revision'];
        $customerId = (string) $baseline['data']['choronai-customers-v1'][0]['id'];
        $count = WorkspaceSnapshotCache::DELTA_LIMIT * WorkspaceSnapshotCache::RESET_AFTER_BATCHES + 1;
        $entries = [];
        for ($i = 1; $i <= $count; $i++) {
            $entries[] = [
                'revision' => $revision + $i, 'collection' => 'choronai-customers-v1',
                'row_id' => $customerId, 'op' => 'upsert', 'created_at' => now(),
            ];
        }
        foreach (array_chunk($entries, 500) as $chunk) {
            DB::table('workspace_changes')->insert($chunk);
        }
        DB::table('workspace_revisions')->where('id', 1)->update(['revision' => $revision + $count]);

        $added = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $revision + $count, 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $added, 'name' => 'After a very long log', 'phone' => '', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();

        $response = $this->getJson("/api/v1/frontend/workspace?since={$revision}");
        $reset = $this->workspaceWire($response);
        $this->assertArrayNotHasKey('delta', $reset);
        $this->assertSame($revision + $count + 1, $reset['revision']);
        $this->assertSame($revision + $count + 1, (int) $response->headers->get('X-Workspace-Revision'));
        $this->assertSame($revision + $count + 1, (int) $response->headers->get('X-Workspace-Current'));
        $this->assertContains($added, array_column($reset['data']['choronai-customers-v1'] ?? [], 'id'));
    }

    public function test_a_tab_polls_only_what_changed_since_its_revision(): void
    {
        $this->actingAsUser('admin021');
        $revision = $this->snapshot()['revision'];
        $id = (string) Str::uuid();
        // The browser sends only the new customer row (a patched save).
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $revision, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'name' => 'Delta', 'phone' => '', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$revision}")->assertOk()->json();
        $this->assertTrue($delta['delta']);
        $this->assertSame($revision + 1, $delta['revision']);
        $this->assertSame(['choronai-customers-v1'], array_keys($delta['data']));
        $this->assertSame($id, $delta['data']['choronai-customers-v1'][0]['id']);
        $this->assertSame([], $delta['removed']);
        $this->assertSame([], $delta['full']);

        // Nothing was saved since: the smallest possible answer.
        $this->getJson('/api/v1/frontend/workspace?since='.($revision + 1))->assertOk()
            ->assertJson(['unchanged' => true])->assertJsonMissingPath('data');
    }

    public function test_another_tab_learns_what_a_sale_moved(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $before = $this->snapshot()['revision'];

        $sale = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/TEST/DELTA', 'date' => now()->toIso8601String(),
                'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'paid' => 32000, 'paymentMethod' => 'Cash',
                'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
            ]], 'remove' => []]]],
        ])->assertOk();

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertSame($sale, $delta['data']['choronai-sales-v1'][0]['id']);
        // The stock moved too, so no tab keeps the old quantity.
        $product = collect($delta['data']['choronai-next-catalog-v1'])->firstWhere('id', $beef->id);
        $this->assertNotNull($product, 'the sold product is in the delta');
        $this->assertArrayNotHasKey('choronai-stockReceives-v1', $delta['data']);
        // Side collections travel by row for this sale (no card/customer, so
        // none are sent), never as whole unbounded lists.
        $this->assertSame([], $delta['full']);
        foreach (['choronai-memberCards-v1', 'choronai-customers-v1', 'choronai-rewardLedger-v1', 'choronai-saleReturns-v1'] as $key) {
            $this->assertArrayNotHasKey($key, $delta['data'], $key);
            $this->assertArrayNotHasKey($key, $delta['removed'], $key);
        }
    }

    public function test_a_removed_sale_is_reported_to_other_tabs(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, ['id' => (string) Str::uuid(),
            'status' => 'open', 'warehouse' => 'Central branch', 'cashInHand' => 0, 'openedAt' => now()->toIso8601String()]]);
        $sale = (string) Str::uuid();
        $this->commit('choronai-sales-v1', fn ($rows) => [...$rows, [
            'id' => $sale, 'reference' => 'SALE/TEST/GONE', 'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
            'paid' => 32000, 'paymentMethod' => 'Cash',
            'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 32000]],
        ]]);
        $before = $this->snapshot()['revision'];

        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [], 'remove' => [$sale]]]],
        ])->assertOk();

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertContains($sale, $delta['removed']['choronai-sales-v1']);
        $this->assertArrayNotHasKey('choronai-sales-v1', $delta['data']);
    }

    public function test_a_revision_older_than_the_log_starts_over(): void
    {
        $this->actingAsUser('admin021');
        $revision = $this->snapshot()['revision'];
        $this->commit('choronai-customers-v1', fn ($rows) => [...$rows, [
            'id' => (string) Str::uuid(), 'name' => 'Pruned', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]]);
        // Like the nightly prune: the rows a stale tab would need are gone.
        \Illuminate\Support\Facades\DB::table('workspace_changes')->delete();

        $reset = $this->workspaceWire($this->getJson("/api/v1/frontend/workspace?since={$revision}"));
        $this->assertArrayHasKey('choronai-sales-v1', $reset['data']);
        $this->assertArrayNotHasKey('delta', $reset);
    }

    public function test_the_delta_keeps_the_readers_permission_limits(): void
    {
        $this->actingAsUser('admin021');
        $before = $this->snapshot()['revision'];
        $id = (string) Str::uuid();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'name' => 'Hidden', 'phone' => '', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();

        // A group without Customers must not receive the row, nor a "removed"
        // that would imply the row once existed for it.
        $sale = UserGroup::where('name', 'sale')->firstOrFail();
        $sale->update(['permissions' => array_values(array_diff($sale->permissions,
            ['customers.view', 'sales.pos', 'memberCards.view', 'memberCards.add', 'memberCards.redeem']))]);
        $this->actingAsUser('cashier01');

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertSame([], $delta['data']['choronai-customers-v1'] ?? []);
        $this->assertSame([], $delta['removed']['choronai-customers-v1'] ?? []);
    }

    public function test_a_receipt_made_by_accepting_a_transfer_reaches_other_tabs(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $issue = (string) Str::uuid();
        $this->commit('choronai-stockIssues-v1', fn ($rows) => [...$rows, [
            'id' => $issue, 'date' => now()->toIso8601String(), 'reference' => 'SIS/TEST/DELTA', 'branch' => 'Central',
            'warehouse' => 'Main warehouse', 'toBranch' => 'Central', 'toWarehouse' => 'Central branch', 'status' => 'pending',
            'items' => [['productId' => $beef->id, 'code' => 'MEAT-001', 'name' => 'Fresh beef', 'quantity' => 10, 'price' => 25000]],
        ]]);
        $before = $this->snapshot()['revision'];

        // The receiving branch accepts by sending the issue row only: Laravel
        // creates the receipt itself, with an id no browser has ever seen.
        $accepted = collect($this->snapshot()['data']['choronai-stockIssues-v1'])->firstWhere('id', $issue);
        $accepted['status'] = 'received';
        $accepted['stockApplied'] = true;
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-stockIssues-v1' => ['rows' => ['upsert' => [$accepted], 'remove' => []]]],
        ])->assertOk();
        $receiptId = DB::table('stock_documents')->where('transfer_id', $issue)->where('kind', 'receive')->value('id');
        $this->assertNotNull($receiptId);
        $ownReceipt = collect($response->json('data.choronai-stockReceives-v1') ?? [])->firstWhere('id', $receiptId);
        $this->assertNotNull($ownReceipt, 'the accepting tab gets the server-made receipt too');
        $this->assertSame($beef->id, $response->json('data.choronai-next-catalog-v1.0.id'));

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $receipt = collect($delta['data']['choronai-stockReceives-v1'] ?? [])->firstWhere('id', $receiptId);
        $this->assertNotNull($receipt, 'the server-made receipt is in the delta');
        $this->assertSame('Central branch', $receipt['warehouse']);
    }

    public function test_a_member_card_sale_returns_only_its_card_customer_and_ledger_rows(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->openRegister();
        $card = MemberCard::where('card_no', '00001')->firstOrFail();
        $before = $this->snapshot()['revision'];

        $sale = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/TEST/CARD', 'date' => now()->toIso8601String(),
                'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 2, 'price' => 32000]],
                'paid' => 64000, 'paymentMethod' => 'Cash', 'memberCard' => '00001',
                'payments' => [['id' => 'P1', 'method' => 'Cash', 'amount' => 64000]],
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertTrue($response->json('patch'));
        $this->assertSame([], $response->json('full'));
        $this->assertCount(1, $response->json('data.choronai-memberCards-v1'));
        $this->assertSame($card->id, $response->json('data.choronai-memberCards-v1.0.id'));
        $this->assertSame(866, $response->json('data.choronai-memberCards-v1.0.awardPoints'));
        $this->assertCount(1, $response->json('data.choronai-customers-v1'));
        $this->assertSame($card->customer_id, $response->json('data.choronai-customers-v1.0.id'));
        $this->assertSame(866, $response->json('data.choronai-customers-v1.0.awardPoints'));
        $entryId = DB::table('reward_entries')->where('event_key', 'sale:'.$sale)->value('id');
        $this->assertNotNull($entryId);
        $this->assertSame($entryId, $response->json('data.choronai-rewardLedger-v1.0.id'));
        $this->assertSame($beef->id, $response->json('data.choronai-next-catalog-v1.0.id'));

        // Another tab gets the same rows by id, never the whole card/ledger lists.
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertSame([], $delta['full']);
        $this->assertCount(1, $delta['data']['choronai-memberCards-v1']);
        $this->assertSame(866, $delta['data']['choronai-memberCards-v1'][0]['awardPoints']);
        $this->assertCount(1, $delta['data']['choronai-customers-v1']);
        $this->assertSame(866, $delta['data']['choronai-customers-v1'][0]['awardPoints']);
        $this->assertSame($entryId, $delta['data']['choronai-rewardLedger-v1'][0]['id']);

        // Deleting it puts the points back and reports only the removed entry.
        $afterSale = $response->json('revision');
        $removed = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $afterSale, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [], 'remove' => [$sale]]]],
        ])->assertOk();
        $this->assertTrue($removed->json('patch'));
        $this->assertSame([], $removed->json('full'));
        $this->assertContains($sale, $removed->json('removed.choronai-sales-v1'));
        $this->assertContains($entryId, $removed->json('removed.choronai-rewardLedger-v1'));
        $this->assertSame(860, $removed->json('data.choronai-memberCards-v1.0.awardPoints'));
        $this->assertSame(860, $removed->json('data.choronai-customers-v1.0.awardPoints'));
        $this->assertSame($beef->id, $removed->json('data.choronai-next-catalog-v1.0.id'));
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));

        $gone = $this->getJson("/api/v1/frontend/workspace?since={$afterSale}")->assertOk()->json();
        $this->assertSame([], $gone['full']);
        $this->assertContains($sale, $gone['removed']['choronai-sales-v1']);
        $this->assertContains($entryId, $gone['removed']['choronai-rewardLedger-v1']);
        $this->assertSame(860, $gone['data']['choronai-memberCards-v1'][0]['awardPoints']);
        $this->assertSame(860, $gone['data']['choronai-customers-v1'][0]['awardPoints']);
    }

    public function test_a_refund_patch_returns_the_server_refund_and_updated_sale(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->openRegister();
        $card = MemberCard::where('card_no', '00001')->firstOrFail();
        $saleId = $this->sell('MEAT-001', 2, ['memberCardNo' => '00001'])->assertCreated()->json('id');
        $sale = Sale::findOrFail($saleId);
        $this->assertSame(866, $card->refresh()->award_points);
        $before = $this->snapshot()['revision'];

        $clientReturn = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-saleReturns-v1' => ['rows' => ['upsert' => [[
                'id' => $clientReturn, 'reference' => 'RET/TEST/1', 'referenceTo' => $sale->reference,
                'date' => now()->toIso8601String(), 'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'grandTotal' => 32000, 'paid' => 32000, 'refundMethod' => 'Cash', 'restock' => true,
            ]], 'remove' => []]]],
        ])->assertOk();
        $serverReturn = DB::table('sale_returns')->where('sale_id', $saleId)->value('id');
        $this->assertNotNull($serverReturn);
        $this->assertNotSame($clientReturn, $serverReturn);

        $this->assertTrue($response->json('patch'));
        $this->assertSame([], $response->json('full'));
        $this->assertContains($clientReturn, $response->json('removed.choronai-saleReturns-v1'));
        $returns = collect($response->json('data.choronai-saleReturns-v1'));
        $this->assertCount(1, $returns);
        $this->assertSame($serverReturn, $returns->first()['id']);
        $saleRow = collect($response->json('data.choronai-sales-v1'))->firstWhere('id', $saleId);
        $this->assertSame(32000, $saleRow['returned']);
        $this->assertSame(863, collect($response->json('data.choronai-memberCards-v1'))->firstWhere('id', $card->id)['awardPoints']);
        $this->assertSame(863, collect($response->json('data.choronai-customers-v1'))->firstWhere('id', $card->customer_id)['awardPoints']);
        $returnEntry = DB::table('reward_entries')->where('event_key', 'return:'.$serverReturn)->first();
        $this->assertNotNull($returnEntry);
        $ledger = collect($response->json('data.choronai-rewardLedger-v1'));
        $this->assertNotNull($ledger->firstWhere('id', $returnEntry->id));
        $this->assertSame('return', $ledger->firstWhere('id', $returnEntry->id)['kind']);
        $this->assertSame(29.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame($beef->id, $response->json('data.choronai-next-catalog-v1.0.id'));

        // A polling tab replaces its temporary return id with the server row.
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertSame([], $delta['full']);
        $this->assertContains($clientReturn, $delta['removed']['choronai-saleReturns-v1']);
        $this->assertSame($serverReturn, $delta['data']['choronai-saleReturns-v1'][0]['id']);
        $this->assertSame(32000, collect($delta['data']['choronai-sales-v1'])->firstWhere('id', $saleId)['returned']);
        $this->assertSame(863, $delta['data']['choronai-memberCards-v1'][0]['awardPoints']);
    }

    public function test_a_reward_redemption_patch_returns_only_its_side_rows(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $card = MemberCard::where('card_no', '00001')->firstOrFail();
        $reward = ProductReward::where('code', 'RW001')->firstOrFail();
        $reward->update(['product_id' => $beef->id, 'quantity' => 0.5]);
        $before = $this->snapshot()['revision'];

        $entry = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $before, 'patch' => true,
            'ops' => ['choronai-rewardLedger-v1' => ['rows' => ['upsert' => [[
                'id' => $entry, 'eventId' => 'redeem:'.$entry, 'kind' => 'redeem',
                'cardId' => $card->id, 'reference' => $reward->code, 'rewardId' => $reward->id,
                'warehouseId' => $this->warehouse('CEN')->id, 'points' => -300,
                'date' => now()->toIso8601String(),
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertTrue($response->json('patch'));
        $this->assertSame([], $response->json('full'));
        $this->assertSame($entry, $response->json('data.choronai-rewardLedger-v1.0.id'));
        $this->assertSame(560, $response->json('data.choronai-memberCards-v1.0.awardPoints'));
        $this->assertSame(560, $response->json('data.choronai-customers-v1.0.awardPoints'));
        $this->assertSame($beef->id, $response->json('data.choronai-next-catalog-v1.0.id'));
        $this->assertSame(29.5, $this->stock('MEAT-001', 'CEN'));

        $delta = $this->getJson("/api/v1/frontend/workspace?since={$before}")->assertOk()->json();
        $this->assertSame([], $delta['full']);
        $this->assertSame($entry, $delta['data']['choronai-rewardLedger-v1'][0]['id']);
        $this->assertSame(560, $delta['data']['choronai-memberCards-v1'][0]['awardPoints']);
        $this->assertSame(560, $delta['data']['choronai-customers-v1'][0]['awardPoints']);
        $this->assertSame($beef->id, $delta['data']['choronai-next-catalog-v1'][0]['id']);
    }

    public function test_a_direct_api_write_makes_other_tabs_start_over(): void
    {
        $this->actingAsUser('admin021');
        $before = $this->snapshot()['revision'];
        // Not a workspace commit: the change log cannot say what moved.
        $this->postJson('/api/v1/customers', ['name' => 'Direct API'])->assertCreated();

        $reset = $this->workspaceWire($this->getJson("/api/v1/frontend/workspace?since={$before}"));
        $this->assertArrayHasKey('choronai-customers-v1', $reset['data']);
        $this->assertNotNull(collect($reset['data']['choronai-customers-v1'])->firstWhere('name', 'Direct API'));
    }

    public function test_the_delta_starts_over_before_the_change_log_exists(): void
    {
        $this->actingAsUser('admin021');
        // One commit, so the reader's revision is behind the server's.
        $this->commit('choronai-stockIssues-v1', fn ($rows) => $rows);
        $revision = $this->snapshot()['revision'];
        $this->assertGreaterThan(0, $revision);
        // New code, database not migrated yet (deploy starts the containers
        // before `migrate --force` runs).
        Schema::drop('workspace_changes');

        $reset = $this->workspaceWire($this->getJson('/api/v1/frontend/workspace?since=0'));
        $this->assertSame($revision, $reset['revision']);
        $this->assertArrayHasKey('choronai-sales-v1', $reset['data']);
    }

    public function test_an_offline_workspace_sale_is_saved_over_stock_and_flagged(): void
    {
        $this->actingAsUser('admin021');
        $beef = $this->product('MEAT-001');
        $this->putJson('/api/v1/settings/system', ['overSelling' => 'no'])->assertOk();
        $register = (string) Str::uuid();
        $this->commit('choronai-registers-v1', fn ($rows) => [...$rows, [
            'id' => $register, 'username' => 'admin021', 'openedAt' => now()->toIso8601String(), 'status' => 'open',
            'warehouse' => 'Central branch', 'branch' => 'Central', 'cashInHand' => 0, 'openNote' => '',
        ]]);
        $sale = (string) Str::uuid();
        $row = [
            'id' => $sale, 'reference' => 'SALE/TEST/OFFLINE', 'date' => now()->toIso8601String(),
            'warehouse' => 'Central branch',
            'items' => [['productId' => $beef->id, 'quantity' => 35, 'price' => 32000]],
            'paid' => 0, 'paymentMethod' => 'Not yet paid', 'payments' => [],
        ];
        $snapshot = $this->snapshot();
        $changes = ['choronai-sales-v1' => [...$snapshot['data']['choronai-sales-v1'], $row]];

        // Online, the server still refuses to sell more than the shelf has.
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'changes' => $changes,
        ])->assertStatus(422);
        $this->assertDatabaseMissing('sales', ['id' => $sale]);
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));

        // A sale rung up offline had stale stock: save it and flag for review.
        $fresh = $this->snapshot();
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $fresh['revision'],
            'changes' => ['choronai-sales-v1' => [...$fresh['data']['choronai-sales-v1'], $row]],
        ], ['X-Choronai-Offline' => '1'])->assertOk();
        $this->assertSame(-5.0, $this->stock('MEAT-001', 'CEN'));
        $saved = Sale::findOrFail($sale);
        $this->assertTrue((bool) $saved->needs_review);
        $this->assertStringContainsString('Stock below zero', (string) $saved->review_reason);
    }
}
