<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class PruneExpiredCacheTest extends ApiTestCase
{
    public function test_expired_cache_rows_are_deleted_and_live_ones_kept(): void
    {
        DB::table('cache')->insert([
            ['key' => 'expired-entry', 'value' => 'old', 'expiration' => time() - 60],
            ['key' => 'live-entry', 'value' => 'current', 'expiration' => time() + 600],
            ['key' => 'permanent-entry', 'value' => 'kept', 'expiration' => 9999999999],
        ]);

        $this->artisan('cache:prune-expired')->assertExitCode(0);

        $this->assertDatabaseMissing('cache', ['key' => 'expired-entry']);
        $this->assertDatabaseHas('cache', ['key' => 'live-entry']);
        $this->assertDatabaseHas('cache', ['key' => 'permanent-entry']);
    }
}
