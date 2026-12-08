<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PruneWorkspaceChanges extends Command
{
    protected $signature = 'workspace:prune {--days=14 : Keep this many days of change history}';

    protected $description = 'Delete workspace change-log rows older than the retention window';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = DB::table('workspace_changes')
            ->where('created_at', '<', Carbon::now()->subDays($days))
            ->delete();
        $this->info("Deleted {$deleted} change rows older than {$days} days.");

        return self::SUCCESS;
    }
}
