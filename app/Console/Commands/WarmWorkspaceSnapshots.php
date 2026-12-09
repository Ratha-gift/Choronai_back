<?php

namespace App\Console\Commands;

use App\Models;
use App\Services\FrontendWorkspace;
use App\Services\WorkspaceSnapshotCache;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the snapshot cache before anyone logs in, so the owner's first visit
 * of the day does not pay for scoring the whole History. A failed user is
 * reported and skipped: the next login just builds it the old way.
 */
class WarmWorkspaceSnapshots extends Command
{
    protected $signature = 'workspace:warm {--user=* : Only these usernames (default: owners and recently active users)}';

    protected $description = 'Build the workspace snapshot cache for owners and recently active users';

    public function handle(WorkspaceSnapshotCache $cache, FrontendWorkspace $workspace): int
    {
        foreach ($this->targets() as $user) {
            $started = microtime(true);
            try {
                $snapshot = $cache->warm($user, $workspace);
                $this->line(sprintf('%s: revision %d in %.1fs', $user->username,
                    $snapshot['revision'], microtime(true) - $started));
            } catch (\Throwable $e) {
                report($e);
                $this->warn($user->username.': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function targets(): Collection
    {
        $names = array_filter((array) $this->option('user'), fn ($name) => is_string($name) && $name !== '');
        if ($names) {
            return Models\User::whereIn('username', $names)->get();
        }

        $hours = max(1, (int) config('workspace.warm_hours', 24));
        $owners = fn ($query) => $query->whereHas('group', fn ($group) => $group->where('is_owner', true));
        // Deleted users stay in the table for old documents but cannot log in.
        $live = fn ($query) => $query->where('username', 'not like', '%#deleted#%');
        if (! Schema::hasTable('personal_access_tokens')) {
            return Models\User::where($live)->where($owners)->get();
        }
        $active = DB::table('personal_access_tokens')
            ->where('tokenable_type', Models\User::class)
            ->where('last_used_at', '>=', now()->subHours($hours))
            ->distinct()->pluck('tokenable_id');

        return Models\User::where($live)
            ->where(fn ($query) => $query->whereIn('id', $active)->orWhere($owners))->get();
    }
}
