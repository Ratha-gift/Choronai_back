<?php

namespace App\Services;

use App\Models;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One built workspace snapshot per user and permission/branch scope. Readers
 * replay the change log on top, so the entry only has to be recent enough to
 * keep that replay small; `workspace:warm` builds it before anyone logs in.
 */
class WorkspaceSnapshotCache
{
    public const PREFIX = 'workspace-snapshot:';

    public function ttl(): int
    {
        return max(60, (int) config('workspace.snapshot_ttl', 900));
    }

    public function key(Models\User $user): string
    {
        return self::PREFIX.$user->id.':'.$this->scope($user);
    }

    public function get(Models\User $user): ?array
    {
        return Cache::get($this->key($user));
    }

    public function put(Models\User $user, array $snapshot): void
    {
        Cache::put($this->key($user), $snapshot, $this->ttl());
    }

    public function build(Request $request, FrontendWorkspace $workspace): array
    {
        return DB::transaction(function () use ($request, $workspace) {
            // One consistent view of the data and its revision without
            // blocking other devices: writers bump the revision in the same
            // transaction as their change.
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $workspace->snapshot($request);
        });
    }

    /** Builds (or re-times) the entry for one user without an HTTP request. */
    public function warm(Models\User $user, FrontendWorkspace $workspace): array
    {
        $cached = $this->get($user);
        $revision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
        if ($cached !== null && $cached['revision'] === $revision) {
            // Nothing was saved since the last build: keep the base and only
            // extend its lifetime instead of rebuilding the same History.
            $this->put($user, $cached);

            return $cached;
        }
        $request = Request::create('/api/v1/frontend/workspace');
        $request->setUserResolver(fn () => $user);
        $snapshot = $this->build($request, $workspace);
        $this->put($user, $snapshot);

        return $snapshot;
    }

    /** Everything besides the data itself that shapes one user's snapshot. */
    private function scope(Models\User $user): string
    {
        return sha1(json_encode([
            $user->id, $user->username, $user->group_id, $user->branch,
            (bool) $user->group?->is_owner,
            collect($user->group?->permissions ?? [])->sort()->values()->all(),
        ]));
    }
}
