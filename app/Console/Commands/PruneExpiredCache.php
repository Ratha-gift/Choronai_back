<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The database cache store keeps expired rows until their key is written
 *  again; snapshots are large, so old ones would otherwise grow the database
 *  and its backups forever. */
class PruneExpiredCache extends Command
{
    protected $signature = 'cache:prune-expired';

    protected $description = 'Delete cache entries whose expiry has passed';

    public function handle(): int
    {
        // Deployments may start this schedule before the cache table exists.
        if (! Schema::hasTable('cache')) {
            $this->info('No cache table to prune.');

            return self::SUCCESS;
        }

        $deleted = DB::table('cache')
            ->where('expiration', '<', time())
            ->delete();
        $this->info("Deleted {$deleted} expired cache entries.");

        return self::SUCCESS;
    }
}
