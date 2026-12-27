<?php

namespace App\Services;

use App\Models;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One built workspace snapshot per user and permission/branch scope. Readers
 * replay the change log on top, so the entry only has to be recent enough to
 * keep that replay small; `workspace:warm` builds it before anyone logs in.
 */
class WorkspaceSnapshotCache
{
    // v2: Mobile App settings (and their base64 images) moved out of the
    // workspace snapshot; old entries must not be served with them.
    public const PREFIX = 'workspace-snapshot:v2:';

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
        $key = $this->key($user);
        $ttl = $this->ttl();
        Cache::put($key, $snapshot, $ttl);
        Cache::put($key.':rev', (int) ($snapshot['revision'] ?? 0), $ttl);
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

    /**
     * Returns the cached snapshot at the current revision, building it once
     * (under a per-entry lock) or replaying the change log over it when other
     * devices saved since.
     */
    public function cached(Request $request, FrontendWorkspace $workspace): array
    {
        $user = $request->user();
        $cached = $this->get($user);
        if ($cached === null) {
            $lock = Cache::lock($this->key($user).'.lock', 30);
            try {
                $cached = $lock->block(10, function () use ($user, $request, $workspace) {
                    $cached = $this->get($user);
                    if ($cached === null) {
                        $cached = $this->build($request, $workspace);
                        $this->put($user, $cached);
                    }

                    return $cached;
                });
            } catch (LockTimeoutException) {
                // A slow build must never turn a login into an error: build
                // beside the lock holder and share the result after this.
                $cached = $this->build($request, $workspace);
                $this->put($user, $cached);

                return $cached;
            }
        }

        $revision = $this->currentRevision();
        if ($revision === (int) $cached['revision']) {
            return $cached;
        }
        $cached = $this->merge($cached, $this->changes($request, $workspace, (int) $cached['revision']));
        $this->put($user, $cached);

        return $cached;
    }

    /** Builds, catches up or re-times the entry for one user without an HTTP request. */
    public function warm(Models\User $user, FrontendWorkspace $workspace): array
    {
        $key = $this->key($user);
        $revision = $this->currentRevision();
        // With the database cache, a matching revision marker lets us push
        // both rows' expiry forward without reading or rewriting the snapshot.
        if (Cache::store()->getStore() instanceof DatabaseStore) {
            $marker = Cache::get($key.':rev');
            if ($marker !== null && (int) $marker === $revision && $this->extend($key)) {
                return ['revision' => $revision];
            }
        }
        $cached = $this->get($user);
        if ($cached !== null && (int) $cached['revision'] === $revision) {
            // Nothing was saved since the last build: keep the base and only
            // extend its lifetime instead of rebuilding or replaying anything.
            $this->put($user, $cached);

            return $cached;
        }
        $request = Request::create('/api/v1/frontend/workspace');
        $request->setUserResolver(fn () => $user);

        return $this->cached($request, $workspace);
    }

    /** Re-times the cached snapshot and its revision marker in place. */
    private function extend(string $key): bool
    {
        $store = Cache::store()->getStore();
        if (! $store instanceof DatabaseStore) {
            return false;
        }
        $config = config('cache.stores.database', []);
        $connection = DB::connection($config['connection'] ?? null);
        $table = $config['table'] ?? 'cache';
        $prefixed = $store->getPrefix().$key;
        $expiration = now()->getTimestamp() + $this->ttl();
        $updated = $connection->table($table)->where('key', $prefixed)
            ->update(['expiration' => $expiration]);
        if ($updated === 0) {
            return false;
        }
        $connection->table($table)->where('key', $prefixed.':rev')
            ->update(['expiration' => $expiration]);

        return true;
    }

    private function currentRevision(): int
    {
        return (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
    }

    /**
     * What other tabs ask for: the rows saved after their revision. Replies in
     * the same shape as a patched commit (data / removed / full), filtered by
     * the same permissions and branch limits as a full snapshot, because every
     * row is re-read through it. An unreachable revision (pruned log, restored
     * database) gets the whole workspace once with `reset`.
     */
    public function changes(Request $request, FrontendWorkspace $workspace, int $since): array
    {
        return DB::transaction(function () use ($request, $workspace, $since) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $revision = $this->currentRevision();
            if ($since === $revision) {
                return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'unchanged' => true];
            }
            $scope = $this->scopeHash($request->user());
            $reset = fn () => ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision,
                'scope' => $scope, 'reset' => true, 'data' => $workspace->snapshot($request)['data']];
            // The table arrives with `migrate`, after the new code is up.
            if (! Schema::hasTable('workspace_changes')) {
                return $reset();
            }
            $oldest = DB::table('workspace_changes')->min('revision');
            // A gap the log cannot cover (rows pruned, a restored database or
            // an impossible number) starts over from the whole workspace.
            if ($since > $revision || $oldest === null || $since < (int) $oldest - 1) {
                return $reset();
            }
            $log = DB::table('workspace_changes')->where('revision', '>', $since)
                ->orderBy('revision')->limit(3001)->get(['collection', 'row_id', 'op']);
            // Rebuilding one collection costs less than merging thousands of
            // ids in the browser.
            if ($log->count() > 3000) {
                return $reset();
            }

            $whole = [];
            $ids = [];
            $removed = [];
            $scopeChanged = false;
            $scopeKeys = [FrontendWorkspace::key('branches'), FrontendWorkspace::key('warehouses')];
            $user = $request->user();
            $permissionsKey = FrontendWorkspace::key('permissions');
            $userGroupsKey = FrontendWorkspace::key('userGroups');
            $usersKey = FrontendWorkspace::key('users');
            $ownId = (string) $user->id;
            $ownGroup = $user->group_id !== null ? (string) $user->group_id : null;
            foreach ($log as $row) {
                // A direct API write (POS, mobile) bumps the revision without
                // describing itself: start over instead of guessing.
                if ($row->op === 'reset' || $row->collection === '*') {
                    return $reset();
                }
                if (in_array($row->collection, $scopeKeys, true)) {
                    $scopeChanged = true;
                }
                // Permission, own group and own user edits can change what this
                // reader sees (or may open), so their open tabs need a full
                // workspace instead of rows filtered with the new rules.
                if ($row->collection === $permissionsKey
                    || ($row->collection === $userGroupsKey
                        && ($row->row_id === null || $row->row_id === '' || (string) $row->row_id === $ownGroup))
                    || ($row->collection === $usersKey
                        && ($row->row_id === null || $row->row_id === '' || (string) $row->row_id === $ownId))) {
                    return $reset();
                }
                if ($row->op === 'full') {
                    $whole[$row->collection] = true;
                } elseif ($row->row_id !== null && $row->row_id !== '') {
                    $ids[$row->collection][$row->row_id] = true;
                    if ($row->op === 'remove') {
                        $removed[$row->collection][$row->row_id] = true;
                    }
                }
            }
            // The branch tree and warehouse links decide which documents a
            // branch-limited reader may see; a change there can hide or reveal
            // many rows the log does not name, so rebuild their workspace.
            if ($scopeChanged && $workspace->isBranchLimited($request->user())) {
                return $reset();
            }
            // `full` is rebuilt for this reader, so what they may not see never
            // leaves the server; a removed ID the reader could not see is
            // harmless (the browser has no row to drop).
            $patchedIds = [];
            foreach ($ids as $key => $byId) {
                if (! isset($whole[$key])) {
                    $patchedIds[$key] = array_keys($byId);
                }
            }
            $wantedKeys = array_values(array_unique([...array_keys($whole), ...array_keys($patchedIds)]));
            $snapshot = $wantedKeys ? $workspace->snapshot($request, $wantedKeys, $patchedIds)['data'] : [];
            $full = [];
            foreach (array_keys($whole) as $key) {
                $full[$key] = $snapshot[$key] ?? [];
                if (! is_array($full[$key])) {
                    continue;
                }
                foreach ($full[$key] as $row) {
                    if (is_array($row) && isset($row['id'])) {
                        unset($removed[$key][(string) $row['id']]);
                    }
                }
            }
            $patched = [];
            foreach ($patchedIds as $key => $byId) {
                $rows = $snapshot[$key] ?? [];
                if ($rows) {
                    $patched[$key] = $rows;
                }
                $visible = [];
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['id'])) {
                        $visible[(string) $row['id']] = true;
                        // The log can name a removal the server refused (an
                        // immutable document). The row is still here, so it
                        // must not be returned in both `data` and `removed`;
                        // readers drop whatever `removed` names.
                        unset($removed[$key][(string) $row['id']]);
                    }
                }
                // An updated row that this reader may not see (it moved to
                // another branch or out of scope) is gone for them: name it in
                // `removed` so their tab and cached snapshot drop the stale row.
                if (! $workspace->canSeeKey($request->user(), $key)) {
                    continue;
                }
                foreach ($byId as $id) {
                    if (! isset($visible[(string) $id])) {
                        $removed[$key][(string) $id] = true;
                    }
                }
            }
            foreach ($removed as $key => $byId) {
                $removed[$key] = array_map('strval', array_keys($byId));
            }

            return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'delta' => true,
                'since' => $since, 'scope' => $scope, 'data' => $patched, 'removed' => $removed, 'full' => $full];
        });
    }

    /** Folds a `since` answer (or a reset) into the cached snapshot. */
    private function merge(array $base, array $delta): array
    {
        if (! empty($delta['reset'])) {
            return ['initialized' => true, 'backend' => 'laravel', 'revision' => $delta['revision'], 'data' => $delta['data']];
        }
        if (! empty($delta['unchanged'])) {
            return $base;
        }
        $data = $base['data'];
        foreach ($delta['full'] ?? [] as $name => $rows) {
            $data[$name] = $rows;
        }
        foreach ($delta['data'] ?? [] as $name => $rows) {
            if (array_key_exists($name, $delta['full'] ?? [])) {
                continue;
            }
            $data[$name] = $this->mergeRows($data[$name] ?? [], $rows);
        }
        foreach ($delta['removed'] ?? [] as $name => $ids) {
            $gone = array_flip(array_map('strval', $ids));
            $data[$name] = array_values(array_filter($data[$name] ?? [],
                fn ($row) => ! is_array($row) || ! isset($row['id']) || ! isset($gone[(string) $row['id']])));
        }

        return ['initialized' => true, 'backend' => 'laravel', 'revision' => $delta['revision'], 'data' => $data];
    }

    private function mergeRows(array $base, array $rows): array
    {
        foreach ($rows as $row) {
            // One-value collections (settings, permissions, logo) are logged
            // whole and replaced above; an id-less row here means "replace".
            if (! is_array($row) || ! isset($row['id'])) {
                return $rows;
            }
        }
        $position = [];
        foreach ($base as $index => $row) {
            if (is_array($row) && isset($row['id'])) {
                $position[(string) $row['id']] = $index;
            }
        }
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            if (isset($position[$id])) {
                $base[$position[$id]] = $row;
            } else {
                $base[] = $row;
                $position[$id] = array_key_last($base);
            }
        }

        return $base;
    }

    /**
     * The permission/branch scope a snapshot belongs to. Public so a browser
     * cache validator can reject a snapshot cached under another login.
     */
    public function scopeHash(Models\User $user): string
    {
        return $this->scope($user);
    }

    /** Everything besides the data itself that shapes one user's snapshot. */
    private function scope(Models\User $user): string
    {
        $branches = Models\Branch::query()->orderBy('id')
            ->get(['id', 'name', 'parent_id', 'kind', 'unit_type'])->toArray();
        $warehouses = Models\Warehouse::query()->orderBy('id')
            ->get(['id', 'branch_id'])->toArray();

        return sha1(json_encode([
            $user->id, $user->username, $user->group_id, $user->branch,
            (bool) $user->group?->is_owner,
            collect($user->group?->permissions ?? [])->sort()->values()->all(),
            // Branch-limited readers are filtered through the tree and the
            // warehouse-to-branch links; when either changes they need a new
            // snapshot instead of reusing rows from the old scope.
            $branches, $warehouses,
        ]));
    }
}
