<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Regression tests for the second workspace-sync audit findings. */
class WorkspaceAuditFixesTest extends ApiTestCase
{
    private function revision(): int
    {
        return (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
    }

    private function resetRows(): int
    {
        return DB::table('workspace_changes')->where('op', 'reset')->count();
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));
    }

    public function test_side_only_requests_do_not_reset_the_workspace(): void
    {
        $this->actingAsUser('admin021');
        $this->getJson('/api/v1/frontend/workspace')->assertOk();
        $revision = $this->revision();
        $resets = $this->resetRows();
        $cashier = User::where('username', 'cashier01')->firstOrFail();

        // A wrong PIN still answers 200 {ok:false}; it is only an audit write.
        $this->postJson('/api/v1/pos/verify-pin', ['pin' => '0000'])->assertOk()->assertJsonPath('ok', false);
        $this->putJson("/api/v1/users/{$cashier->id}/password", ['password' => 'newpass123'])->assertNoContent();
        $this->postJson('/api/v1/pos/devices', [
            'name' => 'Till 2', 'warehouseId' => $this->warehouse('CEN')->id, 'referencePrefix' => 'T2',
        ])->assertCreated();

        $device = $this->postJson('/api/v1/scale/devices', [
            'name' => 'Front counter scale', 'branch' => 'Central', 'protocol' => 'tcp',
            'host' => '192.168.1.50', 'port' => 9100, 'enabled' => true,
        ])->assertCreated()->json('id');
        $code = $this->postJson("/api/v1/scale/devices/{$device}/pair")->assertOk()->json('pairingCode');
        $token = $this->postJson('/api/v1/scale/bridge/pair', ['code' => $code])->assertOk()->json('token');
        $this->postJson('/api/v1/scale/queue', ['deviceIds' => [$device]])->assertOk();
        $jobs = $this->withToken($token)->getJson('/api/v1/scale/bridge/jobs')->assertOk()->json('jobs');
        if ($jobs) {
            $this->withToken($token)->postJson("/api/v1/scale/bridge/jobs/{$jobs[0]['id']}/ack", ['status' => 'done'])->assertOk();
        }
        $this->withToken($token)->postJson('/api/v1/scale/bridge/heartbeat')->assertOk();

        $this->assertSame($revision, $this->revision());
        $this->assertSame($resets, $this->resetRows());

        // A real direct workspace writer still invalidates the delta log.
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $this->assertSame($revision + 1, $this->revision());
        $this->assertSame($resets + 1, $this->resetRows());
    }

    public function test_mobile_app_settings_are_not_part_of_the_workspace_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        // The page loads them from /api/v1/settings/mobile: a base64 banner
        // album must not inflate every reload of the shared workspace.
        $this->assertArrayNotHasKey('choronai-mobile-settings-v1', $snapshot['data']);
    }

    public function test_mobile_settings_saves_do_not_reset_the_workspace(): void
    {
        $this->actingAsUser('admin021');
        $this->getJson('/api/v1/frontend/workspace')->assertOk();
        $revision = $this->revision();
        $resets = $this->resetRows();

        $this->putJson('/api/v1/settings/mobile', [
            'announcement' => 'Direct save',
            'banners' => [],
        ])->assertOk();

        $this->assertSame($revision, $this->revision());
        $this->assertSame($resets, $this->resetRows());
    }

    public function test_legacy_mobile_settings_commits_are_ignored_without_wedging_sync(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-mobile-settings-v1' => ['fields' => ['announcement' => 'old tab'], 'removed' => []]],
        ])->assertOk();
    }

    public function test_full_snapshot_exposes_revision_and_scope_headers(): void
    {
        $this->actingAsUser('admin021');
        $response = $this->getJson('/api/v1/frontend/workspace')->assertOk();
        $body = $response->json();
        $this->assertSame((string) $body['revision'], $response->headers->get('X-Workspace-Revision'));
        $this->assertSame($body['scope'], $response->headers->get('X-Workspace-Scope'));

        $meta = $this->getJson('/api/v1/frontend/workspace?meta=1')->assertOk();
        $this->assertSame((string) $meta->json('revision'), $meta->headers->get('X-Workspace-Revision'));
        $this->assertSame($meta->json('scope'), $meta->headers->get('X-Workspace-Scope'));
    }

    public function test_workspace_meta_names_the_scope_of_the_cached_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $meta = $this->getJson('/api/v1/frontend/workspace?meta=1')->assertOk()->json();
        $this->assertIsString($meta['scope']);
        $this->assertNotSame('', $meta['scope']);

        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertSame($meta['scope'], $snapshot['scope']);
        $this->assertSame($meta['revision'], $snapshot['revision']);

        // The scope must follow the permission/branch set: an owner snapshot
        // cached in one browser may never be reused by another scope.
        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $staff = $this->getJson('/api/v1/frontend/workspace?meta=1')->assertOk()->json();
        $this->assertNotSame($meta['scope'], $staff['scope']);
    }

    public function test_image_uploads_do_not_reset_the_workspace(): void
    {
        config([
            'filesystems.disks.r2.bucket' => 'choronai-pos',
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.url' => null,
        ]);
        Storage::fake('r2');
        $this->actingAsUser('admin021');
        $revision = $this->revision();
        $resets = $this->resetRows();

        $path = $this->post('/api/v1/uploads/images', [
            'folder' => 'products', 'image' => $this->png('beef.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('path');
        $this->deleteJson('/api/v1/uploads/images/'.$path)->assertNoContent();

        $this->assertSame($revision, $this->revision());
        $this->assertSame($resets, $this->resetRows());
    }

    public function test_leading_zero_phone_and_plu_edits_are_saved(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $customerId = (string) Str::uuid();
        $added = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                'id' => $customerId, 'name' => 'Zero Phone', 'phone' => '012345678', 'company' => '', 'email' => '',
                'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
            ]], 'remove' => []]]],
        ])->assertOk();
        $customer = $added->json('data.choronai-customers-v1.0');

        $patched = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $added->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [[
                ...$customer, 'phone' => '12345678',
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertSame('12345678', $patched->json('data.choronai-customers-v1.0.phone'));
        $this->assertDatabaseHas('customers', ['id' => $customerId, 'phone' => '12345678']);

        $productId = (string) Str::uuid();
        $addedProduct = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $patched->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [[
                'id' => $productId, 'sku' => 'ZERO-1', 'pluCode' => '00123', 'name' => 'Zero PLU', 'type' => 'standard',
                'category' => 'other', 'unit' => 'kg', 'price' => 10000, 'cost' => 5000, 'alertQuantity' => 1,
                'gallery' => [], 'stockByLocation' => [],
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $productId, 'plu_code' => '00123']);
        $product = $addedProduct->json('data.choronai-next-catalog-v1.0');

        $patchedProduct = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $addedProduct->json('revision'), 'partial' => true, 'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [[
                ...$product, 'pluCode' => '123',
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertSame('123', $patchedProduct->json('data.choronai-next-catalog-v1.0.pluCode'));
        $this->assertSame('123', Product::whereKey($productId)->value('plu_code'));
    }

    public function test_a_sale_moved_out_of_a_branch_leaves_the_delta_and_cached_snapshot(): void
    {
        $this->actingAsUser('admin021');
        $saleGroup = UserGroup::where('name', 'sale')->firstOrFail();
        $saleGroup->update(['permissions' => array_values(array_unique([...$saleGroup->permissions, 'sales.view']))]);
        User::where('username', 'cashier01')->update(['branch' => 'Central']);

        $this->openRegister('CEN');
        $saleId = $this->sell('MEAT-001', 1)->assertCreated()->json('id');

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $before = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertContains($saleId, array_column($before['data']['choronai-sales-v1'], 'id'));
        $revision = $before['revision'];

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('admin021');
        $owner = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $sale = collect($owner['data']['choronai-sales-v1'])->firstWhere('id', $saleId);
        $this->assertNotNull($sale);
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $owner['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                ...$sale, 'warehouse' => 'Main warehouse',
            ]], 'remove' => []]]],
        ])->assertOk();
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'warehouse_id' => $this->warehouse('MAIN')->id]);

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $delta = $this->getJson("/api/v1/frontend/workspace?since={$revision}")->assertOk()->json();
        $this->assertContains($saleId, $delta['removed']['choronai-sales-v1'] ?? []);
        $this->assertNotContains($saleId, array_column($delta['data']['choronai-sales-v1'] ?? [], 'id'));

        $full = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertNotContains($saleId, array_column($full['data']['choronai-sales-v1'], 'id'));
    }

    public function test_branch_tree_changes_invalidate_a_cached_snapshot_scope(): void
    {
        $company = Branch::create(['name' => 'Choronai Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $areaA = Branch::create(['name' => 'Kandal', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $areaB = Branch::create(['name' => 'Phnom Penh', 'kind' => 'area', 'area_type' => 'phnom_penh', 'parent_id' => $unit->id]);
        $shopA = Branch::create(['name' => 'Shop A', 'kind' => 'branch', 'parent_id' => $areaA->id]);
        $shopB = Branch::create(['name' => 'Shop B', 'kind' => 'branch', 'parent_id' => $areaB->id]);
        $wa = Warehouse::create(['code' => 'WA', 'name' => 'Shop A warehouse', 'type' => 'branch', 'branch_id' => $shopA->id]);
        $wb = Warehouse::create(['code' => 'WB', 'name' => 'Shop B warehouse', 'type' => 'branch', 'branch_id' => $shopB->id]);

        Sale::create(['reference' => 'SALE/A/1', 'date' => now(), 'warehouse_id' => $wa->id,
            'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed']);
        Sale::create(['reference' => 'SALE/B/1', 'date' => now(), 'warehouse_id' => $wb->id,
            'total' => 1000, 'grand_total' => 1000, 'paid' => 1000, 'status' => 'completed']);

        $group = UserGroup::updateOrCreate(
            ['name' => 'area-manager'],
            ['description' => 'Area manager', 'permissions' => ['sales.view', 'branches.'.$areaA->id]],
        );
        User::where('username', 'cashier01')->update(['group_id' => $group->id, 'branch' => '']);
        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');

        $first = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertSame(['SALE/A/1'], array_column($first['data']['choronai-sales-v1'], 'reference'));

        // Moving Shop B under Area A widens the scope without any document
        // write: the cached snapshot must be rebuilt with SALE/B/1.
        $shopB->update(['parent_id' => $areaA->id]);
        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $widened = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $references = array_column($widened['data']['choronai-sales-v1'], 'reference');
        sort($references);
        $this->assertSame(['SALE/A/1', 'SALE/B/1'], $references);

        // Moving it back hides SALE/B/1 again instead of serving the stale cache.
        $shopB->update(['parent_id' => $areaB->id]);
        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $narrowed = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertSame(['SALE/A/1'], array_column($narrowed['data']['choronai-sales-v1'], 'reference'));
    }

    public function test_scale_settings_sync_through_the_workspace(): void
    {
        // Older rows stored booleans; the browser form uses enable/disable.
        \App\Models\Setting::updateOrCreate(['scope' => 'scale'], ['values' => ['scale_enabled' => true]]);
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertSame('enable', $snapshot['data']['choronai-scale-settings-v1']['scaleEnabled']);
        $this->getJson('/api/v1/scale/rule')->assertOk()->assertJsonPath('scaleEnabled', true);

        $saved = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-scale-settings-v1' => ['fields' => [
                'scaleEnabled' => 'disable', 'barcodePrefix' => '23', 'pluDigits' => '5',
                'weightDigits' => '4', 'weightDecimals' => '2',
            ], 'removed' => []]],
        ])->assertOk();
        $this->assertSame('disable', $saved->json('full.choronai-scale-settings-v1.scaleEnabled'));
        $this->assertSame('23', $saved->json('full.choronai-scale-settings-v1.barcodePrefix'));

        $this->getJson('/api/v1/scale/rule')->assertOk()->assertJson([
            'scaleEnabled' => false, 'barcodePrefix' => '23', 'pluDigits' => 5,
            'weightDigits' => 4, 'weightDecimals' => 2,
        ]);
        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$snapshot['revision'])->assertOk()->json();
        $this->assertSame('disable', $delta['full']['choronai-scale-settings-v1']['scaleEnabled']);
    }

    public function test_permission_and_own_user_changes_reset_other_tabs(): void
    {
        $this->actingAsUser('admin021');
        $admin = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $saleGroup = UserGroup::where('name', 'sale')->firstOrFail();
        $permissions = $admin['data']['choronai-permissions-v1'];
        $permissions[$saleGroup->id] = [...($permissions[$saleGroup->id] ?? []), 'customers.view' => true];

        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $admin['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-permissions-v1' => ['fields' => $permissions, 'removed' => []]],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $reset = $this->getJson('/api/v1/frontend/workspace?since='.$admin['revision'])->assertOk()->json();
        $this->assertTrue($reset['reset'] ?? false);
        $this->assertNotEmpty($reset['data']['choronai-permissions-v1']);

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('admin021');
        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $users = $fresh['data']['choronai-users-v1'];
        $row = collect($users)->firstWhere('id', $cashier->id);
        $row['branch'] = 'Central';
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $fresh['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-users-v1' => ['rows' => ['upsert' => [$row], 'remove' => []]]],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAsUser('cashier01');
        $own = $this->getJson('/api/v1/frontend/workspace?since='.$fresh['revision'])->assertOk()->json();
        $this->assertTrue($own['reset'] ?? false);
        $this->assertSame('Central', collect($own['data']['choronai-users-v1'])->firstWhere('id', $cashier->id)['branch']);
    }

    public function test_linking_a_branch_returns_and_logs_the_warehouse_and_old_branch(): void
    {
        $branchA = Branch::create(['name' => 'Shop A', 'kind' => 'branch']);
        $branchB = Branch::create(['name' => 'Shop B', 'kind' => 'branch']);
        $wa = Warehouse::create(['code' => 'WA', 'name' => 'Shop A warehouse', 'type' => 'branch', 'branch_id' => $branchA->id]);
        $wb = Warehouse::create(['code' => 'WB', 'name' => 'Shop B warehouse', 'type' => 'branch', 'branch_id' => $branchB->id]);

        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $branch = collect($snapshot['data']['choronai-branches-v1'])->firstWhere('id', $branchB->id);
        $branch['warehouse'] = 'Shop A warehouse';
        $patched = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-branches-v1' => ['rows' => ['upsert' => [$branch], 'remove' => []]]],
        ])->assertOk();

        $this->assertTrue($patched->json('patch'));
        $returnedWarehouses = collect($patched->json('data.choronai-warehouses-v1'))->keyBy('id');
        $this->assertSame('Shop B', $returnedWarehouses[$wa->id]['branch']);
        $this->assertSame(Branch::query()->first()->name, $returnedWarehouses[$wb->id]['branch']);
        $returnedBranches = collect($patched->json('data.choronai-branches-v1'))->keyBy('id');
        $this->assertSame('', $returnedBranches[$branchA->id]['warehouse']);
        $this->assertSame('Shop A warehouse', $returnedBranches[$branchB->id]['warehouse']);
        $this->assertDatabaseHas('warehouses', ['id' => $wa->id, 'branch_id' => $branchB->id]);
        // The old warehouse of the branch is detached instead of staying linked.
        $this->assertDatabaseHas('warehouses', ['id' => $wb->id, 'branch_id' => null]);

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$snapshot['revision'])->assertOk()->json();
        $branches = collect($delta['data']['choronai-branches-v1'] ?? [])->keyBy('id');
        $this->assertSame('', $branches[$branchA->id]['warehouse']);
        $this->assertSame('Shop A warehouse', $branches[$branchB->id]['warehouse']);
        $warehouses = collect($delta['data']['choronai-warehouses-v1'] ?? [])->keyBy('id');
        $this->assertSame('Shop B', $warehouses[$wa->id]['branch']);
        $this->assertSame(Branch::query()->first()->name, $warehouses[$wb->id]['branch']);
    }

    public function test_master_renames_refresh_derived_labels_in_patch_cache_and_delta(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $saleId = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $baseline = $snapshot['revision'];
        $cen = $this->warehouse('CEN');
        $branch = Branch::whereKey($cen->branch_id)->firstOrFail();
        $register = collect($snapshot['data']['choronai-registers-v1'])->first();

        $warehouse = collect($snapshot['data']['choronai-warehouses-v1'])->firstWhere('id', $cen->id);
        $warehouse['name'] = 'CEN Main renamed';
        $renamedWarehouse = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-warehouses-v1' => ['rows' => ['upsert' => [$warehouse], 'remove' => []]]],
        ])->assertOk();
        $this->assertSame('CEN Main renamed', $renamedWarehouse->json('data.choronai-warehouses-v1.0.name'));
        $branches = collect($renamedWarehouse->json('data.choronai-branches-v1') ?? [])->keyBy('id');
        $this->assertSame('CEN Main renamed', $branches[$branch->id]['warehouse'] ?? null);
        $sales = collect($renamedWarehouse->json('data.choronai-sales-v1') ?? [])->keyBy('id');
        $this->assertSame('CEN Main renamed', $sales[$saleId]['warehouse'] ?? null);
        $registers = collect($renamedWarehouse->json('data.choronai-registers-v1') ?? [])->keyBy('id');
        $this->assertSame('CEN Main renamed', $registers[$register['id']]['warehouse'] ?? null);

        // The cached full snapshot is merged from the change log, not rebuilt,
        // so it must carry the same new label.
        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $freshSales = collect($fresh['data']['choronai-sales-v1'])->keyBy('id');
        $this->assertSame('CEN Main renamed', $freshSales[$saleId]['warehouse']);

        $branchRow = collect($fresh['data']['choronai-branches-v1'])->firstWhere('id', $branch->id);
        $branchRow['name'] = 'Central renamed';
        $renamedBranch = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $fresh['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-branches-v1' => ['rows' => ['upsert' => [$branchRow], 'remove' => []]]],
        ])->assertOk();
        $warehouses = collect($renamedBranch->json('data.choronai-warehouses-v1') ?? [])->keyBy('id');
        $this->assertSame('Central renamed', $warehouses[$cen->id]['branch'] ?? null);
        $branchSales = collect($renamedBranch->json('data.choronai-sales-v1') ?? [])->keyBy('id');
        $this->assertSame('Central renamed', $branchSales[$saleId]['branch'] ?? null);

        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$baseline)->assertOk()->json();
        $deltaSales = collect($delta['data']['choronai-sales-v1'] ?? [])->keyBy('id');
        $this->assertSame('CEN Main renamed', $deltaSales[$saleId]['warehouse'] ?? null);
        $this->assertSame('Central renamed', $deltaSales[$saleId]['branch'] ?? null);
        $deltaBranches = collect($delta['data']['choronai-branches-v1'] ?? [])->keyBy('id');
        $this->assertSame('CEN Main renamed', $deltaBranches[$branch->id]['warehouse'] ?? null);
    }

    public function test_master_contact_and_user_renames_refresh_lookup_and_document_labels(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $saleId = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $customer = collect($snapshot['data']['choronai-customers-v1'])->firstWhere('code', 'CUS0002');
        $customer['phone'] = '099 999 999';
        $patchedCustomer = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-customers-v1' => ['rows' => ['upsert' => [$customer], 'remove' => []]]],
        ])->assertOk();
        $cards = collect($patchedCustomer->json('data.choronai-memberCards-v1') ?? []);
        $this->assertNotEmpty($cards);
        $this->assertSame(['099 999 999'], $cards->pluck('customer')->unique()->values()->all());

        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $admin = User::where('username', 'admin021')->firstOrFail();
        $adminRow = collect($fresh['data']['choronai-users-v1'])->firstWhere('id', $admin->id);
        $adminRow['username'] = 'admin021-renamed';
        $patchedUser = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $fresh['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-users-v1' => ['rows' => ['upsert' => [$adminRow], 'remove' => []]]],
        ])->assertOk();
        $sales = collect($patchedUser->json('data.choronai-sales-v1') ?? [])->keyBy('id');
        $this->assertSame('admin021-renamed', $sales[$saleId]['createdBy'] ?? null);

        $current = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $group = collect($current['data']['choronai-userGroups-v1'])->firstWhere('name', 'sale');
        $group['description'] = 'Sale Team';
        $patchedGroup = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $current['revision'], 'partial' => true, 'patch' => true,
            'ops' => ['choronai-userGroups-v1' => ['rows' => ['upsert' => [$group], 'remove' => []]]],
        ])->assertOk();
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $userRows = collect($patchedGroup->json('data.choronai-users-v1') ?? [])->keyBy('id');
        $this->assertSame('Sale Team', $userRows[$cashier->id]['group'] ?? null);
    }

    public function test_a_partial_save_returns_stock_rows_for_moved_products(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();

        $sale = (string) Str::uuid();
        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'partial' => true,
            'ops' => ['choronai-sales-v1' => ['rows' => ['upsert' => [[
                'id' => $sale, 'reference' => 'SALE/PARTIAL/STOCK', 'date' => now()->toIso8601String(),
                'warehouse' => 'Central branch',
                'items' => [['productId' => $beef->id, 'quantity' => 1, 'price' => 32000]],
                'paid' => 32000, 'paymentMethod' => 'Cash',
                'payments' => [['id' => 'P-STOCK', 'method' => 'Cash', 'amount' => 32000]],
            ]], 'remove' => []]]],
        ])->assertOk();

        $this->assertTrue($response->json('partial'));
        $catalog = collect($response->json('data.choronai-next-catalog-v1') ?? [])->keyBy('id');
        $this->assertTrue($catalog->has($beef->id));
        $row = $catalog->get($beef->id);
        $this->assertContains(29.0, array_map('floatval', array_values($row['stockByLocation'])));
    }
}
