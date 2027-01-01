<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WorkspaceSnapshotCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** `workspace:warm` builds the login snapshot ahead of time. */
class WorkspaceWarmTest extends ApiTestCase
{
    public function test_warm_builds_the_snapshot_before_the_login(): void
    {
        $user = User::where('username', 'admin021')->firstOrFail();

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();

        $cache = app(WorkspaceSnapshotCache::class);
        $snapshot = $cache->get($user);
        $this->assertNotNull($snapshot);
        $this->assertArrayHasKey('choronai-sales-v1', $snapshot['data']);
        $row = collect($snapshot['data']['choronai-users-v1'])->firstWhere('id', $user->id);
        $this->assertNotNull($row);

        // The next read is answered from that entry: a direct row rewrite (no
        // revision bump, no change-log row) stays hidden, so the cache hit is
        // proven the same way as the controller's own cache tests.
        DB::table('users')->where('id', $user->id)->update(['first_name' => 'Warmed behind the cache']);

        $this->actingAsUser('admin021');
        $fresh = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $this->assertSame($snapshot['revision'], $fresh['revision']);
        $served = collect($fresh['data']['choronai-users-v1'] ?? [])->firstWhere('id', $user->id);
        $this->assertIsArray($served, 'users rows: '.json_encode(array_slice($fresh['data']['choronai-users-v1'] ?? [], 0, 2)));
        // The HTTP response camel-cases keys; the cached row is the same data.
        $this->assertSame($row['first_name'], $served['firstName']);
    }

    public function test_warm_keeps_the_entry_while_the_revision_is_unchanged(): void
    {
        $user = User::where('username', 'admin021')->firstOrFail();
        $cache = app(WorkspaceSnapshotCache::class);

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $first = $cache->get($user);
        $original = collect($first['data']['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001')['name'];

        // Same revision: the warm run re-times the entry instead of rebuilding.
        DB::table('products')->where('sku', 'MEAT-001')->update(['name' => 'Renamed behind the cache']);
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $second = $cache->get($user);
        $this->assertSame($first['revision'], $second['revision']);
        $this->assertSame($original, collect($second['data']['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001')['name']);

        // A real workspace commit: the warm run keeps the pre-rendered bytes
        // (the browser catches up with `?since=` on login), so it does not
        // decode/merge/re-encode the whole snapshot every 10 minutes.
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $catalog = array_map(fn ($row) => $row['sku'] === 'MEAT-001'
            ? [...$row, 'name' => 'Renamed through workspace'] : $row, $snapshot['data']['choronai-next-catalog-v1']);
        $customer = (string) \Illuminate\Support\Str::uuid();
        $customers = [...$snapshot['data']['choronai-customers-v1'], [
            'id' => $customer, 'name' => 'Warmed customer', 'phone' => '', 'company' => '', 'email' => '',
            'customerGroup' => 'General', 'priceGroup' => '', 'address' => '', 'code' => '', 'awardPoints' => 0,
        ]];
        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) \Illuminate\Support\Str::uuid(), 'revision' => $snapshot['revision'],
            'changes' => ['choronai-next-catalog-v1' => $catalog, 'choronai-customers-v1' => $customers],
        ])->assertOk();

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $third = $cache->get($user);
        $this->assertSame($first['revision'], $third['revision']);
        $delta = $this->getJson('/api/v1/frontend/workspace?since='.$first['revision'])->assertOk()->json();
        $catalogDelta = $delta['data']['choronai-next-catalog-v1'] ?? $delta['full']['choronai-next-catalog-v1'] ?? [];
        $customersDelta = $delta['data']['choronai-customers-v1'] ?? $delta['full']['choronai-customers-v1'] ?? [];
        $this->assertSame('Renamed through workspace', collect($catalogDelta)->firstWhere('sku', 'MEAT-001')['name']);
        $this->assertNotNull(collect($customersDelta)->firstWhere('id', $customer));
    }

    public function test_warm_rebuilds_when_the_gap_exceeds_one_delta_batch(): void
    {
        $user = User::where('username', 'admin021')->firstOrFail();
        $cache = app(WorkspaceSnapshotCache::class);
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $first = $cache->get($user);

        $customerId = DB::table('customers')->value('id');
        $customerId = $customerId ? (string) $customerId : (string) \Illuminate\Support\Str::uuid();
        $revision = (int) $first['revision'];
        $entries = [];
        for ($i = 1; $i <= WorkspaceSnapshotCache::DELTA_LIMIT + 1; $i++) {
            $entries[] = [
                'revision' => $revision + $i, 'collection' => 'choronai-customers-v1',
                'row_id' => $customerId, 'op' => 'upsert', 'created_at' => now(),
            ];
        }
        foreach (array_chunk($entries, 500) as $chunk) {
            DB::table('workspace_changes')->insert($chunk);
        }
        DB::table('workspace_revisions')->where('id', 1)->update(['revision' => $revision + count($entries)]);
        DB::table('products')->where('sku', 'MEAT-001')->update(['name' => 'Renamed behind a long log']);

        // Within the rebuild interval the stale bytes are kept.
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $this->assertSame($first['revision'], $cache->get($user)['revision']);

        // Once the interval has passed the next warm run rebuilds it.
        Cache::forget($cache->key($user).':built');
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $second = $cache->get($user);
        $this->assertSame($revision + count($entries), $second['revision']);
        $this->assertSame('Renamed behind a long log', collect($second['data']['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001')['name']);
    }

    public function test_warm_extends_the_entry_in_place_with_the_database_cache(): void
    {
        config(['cache.default' => 'database']);
        $user = User::where('username', 'admin021')->firstOrFail();
        $cache = app(WorkspaceSnapshotCache::class);

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $store = Cache::store()->getStore();
        $this->assertInstanceOf(\Illuminate\Cache\DatabaseStore::class, $store);
        $key = $store->getPrefix().$cache->key($user);
        $this->assertSame(2, DB::table('cache')->whereIn('key', [$key, $key.':rev'])->count());

        $before = $cache->get($user);
        $value = DB::table('cache')->where('key', $key)->value('value');
        // The entry is close to expiring; the next warm run only pushes both
        // rows' expiry forward and leaves the stored snapshot bytes untouched.
        DB::table('cache')->whereIn('key', [$key, $key.':rev'])->update(['expiration' => time() + 30]);

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();

        $min = (int) DB::table('cache')->whereIn('key', [$key, $key.':rev'])->min('expiration');
        $this->assertGreaterThan(time() + 60, $min);
        $this->assertSame($value, DB::table('cache')->where('key', $key)->value('value'));
        $this->assertSame($before['revision'], $cache->get($user)['revision']);
    }

    public function test_warm_rebuilds_when_the_change_log_cannot_cover_the_gap(): void    {
        $user = User::where('username', 'admin021')->firstOrFail();
        $cache = app(WorkspaceSnapshotCache::class);
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $first = $cache->get($user);

        DB::table('products')->where('sku', 'MEAT-001')->update(['name' => 'Rebuilt behind the cache']);
        DB::table('workspace_changes')->delete();
        DB::table('workspace_revisions')->where('id', 1)->increment('revision');

        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $second = $cache->get($user);
        $this->assertSame($first['revision'] + 1, $second['revision']);
        $this->assertSame('Rebuilt behind the cache', collect($second['data']['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001')['name']);
    }

    public function test_an_unknown_user_is_skipped(): void
    {
        $this->artisan('workspace:warm', ['--user' => ['nobody-warm']])->assertSuccessful();
    }

    public function test_the_default_targets_include_recently_active_users(): void
    {
        $user = User::where('username', 'admin021')->firstOrFail();
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class, 'tokenable_id' => $user->id,
            'name' => 'warm-test', 'token' => str_repeat('a', 64), 'abilities' => '["*"]',
            'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('workspace:warm')->assertSuccessful();

        $this->assertNotNull(app(WorkspaceSnapshotCache::class)->get($user));
    }
}
