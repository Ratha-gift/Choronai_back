<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WorkspaceSnapshotCache;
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

        // A real revision bump means the shop changed: the entry is rebuilt.
        DB::table('workspace_revisions')->where('id', 1)->increment('revision');
        $this->artisan('workspace:warm', ['--user' => ['admin021']])->assertSuccessful();
        $third = $cache->get($user);
        $this->assertSame($first['revision'] + 1, $third['revision']);
        $this->assertSame('Renamed behind the cache', collect($third['data']['choronai-next-catalog-v1'])->firstWhere('sku', 'MEAT-001')['name']);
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
