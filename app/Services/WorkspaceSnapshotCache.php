<?php

namespace App\Services;

use App\Http\Middleware\ConvertCase;
use App\Models;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One built workspace snapshot per user and permission/branch scope. Readers
 * replay the change log on top, so the entry only has to be recent enough to
 * keep that replay small; `workspace:warm` builds it before anyone logs in.
 *
 * The entry is the gzipped wire JSON (camelCase, permission filtered), not a
 * PHP array: serving a full workspace then only copies compressed bytes, and
 * the browser catches up from the change log with `?since=`.
 */
class WorkspaceSnapshotCache
{
    // v3: gzipped wire JSON instead of a serialized PHP snapshot array.
    public const PREFIX = 'workspace-snapshot:v3:';

    // Biggest change-log batch sent in one delta answer. Bigger gaps are
    // replayed in a few bounded answers instead of resetting to the whole
    // workspace (which is mostly every sale the shop ever made).
    public const DELTA_LIMIT = 3000;

    // Beyond this many batches, one full snapshot is cheaper for the login
    // than dozens of sequential delta round trips.
    public const RESET_AFTER_BATCHES = 3;

    public function ttl(): int
    {
        return max(60, (int) config('workspace.snapshot_ttl', 900));
    }

    public function key(Models\User $user): string
    {
        return $this->keyFor($user, $this->scope($user));
    }

    private function keyFor(Models\User $user, string $scope): string
    {
        return self::PREFIX.$user->id.':'.$scope;
    }

    /** Decodes the cached entry for callers that still need a PHP snapshot. */
    public function get(Models\User $user): ?array
    {
        $body = Cache::get($this->key($user));
        if (! is_string($body) || $body === '') {
            return null;
        }
        $json = @gzdecode($body);
        if ($json === false) {
            return null;
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return null;
        }
        $snapshot = ConvertCase::keys($decoded, Str::snake(...));
        unset($snapshot['scope']);

        return $snapshot;
    }

    public function put(Models\User $user, array $snapshot): void
    {
        $scope = $this->scopeHash($user);
        $wire = ConvertCase::keys([...$snapshot, 'scope' => $scope], Str::camel(...));
        $json = json_encode($wire, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }
        $this->putRaw($user, gzencode($json, 4), (int) ($snapshot['revision'] ?? 0));
    }

    private function putRaw(Models\User $user, string $body, int $revision): void
    {
        $key = $this->key($user);
        $ttl = $this->ttl();
        Cache::put($key, $body, $ttl);
        Cache::put($key.':rev', $revision, $ttl);
        Cache::put($key.':built', time(), $this->rebuildInterval());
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
     * Serves the pre-rendered workspace for the initial browser load and for
     * `?since=` resets. It may be a few revisions behind: the browser replays
     * `?since=` immediately, so no huge PHP array is decoded, copied or
     * re-encoded on the request. A reset asks for at least `$minRevision`.
     *
     * @return array{revision:int, scope:string, body:string}
     */
    public function raw(Request $request, FrontendWorkspace $workspace, int $minRevision = 0): array
    {
        $user = $request->user();
        $scope = $this->scopeHash($user);
        $key = $this->keyFor($user, $scope);
        $body = Cache::get($key);
        $revision = Cache::get($key.':rev');
        if ($this->usableRaw($request, $workspace, $body, $revision, $minRevision)) {
            return ['revision' => (int) $revision, 'scope' => $scope, 'body' => $body];
        }
        $lock = Cache::lock($key.'.lock', 180);
        try {
            return $lock->block(10, function () use ($request, $workspace, $user, $key, $scope, $minRevision) {
                $body = Cache::get($key);
                $revision = Cache::get($key.':rev');
                if ($this->usableRaw($request, $workspace, $body, $revision, $minRevision)) {
                    return ['revision' => (int) $revision, 'scope' => $scope, 'body' => $body];
                }

                return $this->buildRaw($request, $workspace, $user, $key, $scope);
            });
        } catch (LockTimeoutException) {
            // Another request is already building this entry. Serve the old
            // bytes (the browser catches up by delta) instead of starting a
            // second giant build that could exhaust the small server's RAM.
            $body = Cache::get($key);
            $revision = Cache::get($key.':rev');
            if ($this->usableRaw($request, $workspace, $body, $revision, $minRevision)) {
                return ['revision' => (int) $revision, 'scope' => $scope, 'body' => $body];
            }
            if (is_string($body) && $body !== '' && $revision !== null
                && ($minRevision === 0 || (int) $revision <= $minRevision)) {
                return ['revision' => (int) $revision, 'scope' => $scope, 'body' => $body];
            }

            return $this->buildRaw($request, $workspace, $user, $key, $scope);
        }
    }

    /** Whether the stored bytes can be served for this request/revision. */
    private function usableRaw(Request $request, FrontendWorkspace $workspace, mixed $body, mixed $revision, int $minRevision): bool
    {
        if (! is_string($body) || $body === '' || $revision === null) {
            return false;
        }
        $revision = (int) $revision;
        if (! $this->withinGap($revision)) {
            return false;
        }
        if ($revision >= $minRevision) {
            return true;
        }

        // A reset can reuse an older snapshot when the change log replays
        // every row after it in a single bounded batch.
        return $minRevision > 0
            && $this->logCovers($request->user(), $workspace, $revision, $this->currentRevision());
    }

    /** Whether a stored snapshot is close enough to current to replay cheaply. */
    private function withinGap(int $revision): bool
    {
        if (! Schema::hasTable('workspace_changes')) {
            return true;
        }

        // Stop at the first row past the batch limit instead of counting a
        // long change log on every read.
        return DB::table('workspace_changes')->where('revision', '>', $revision)
            ->offset(self::DELTA_LIMIT)->limit(1)->get(['id'])->isEmpty();
    }

    /** Builds the snapshot, renders the wire JSON and stores it gzipped. */
    private function buildRaw(Request $request, FrontendWorkspace $workspace, Models\User $user, string $key, string $scope): array
    {
        $snapshot = $this->build($request, $workspace);
        $revision = (int) ($snapshot['revision'] ?? $this->currentRevision());
        $body = $this->encodeWireGzip($snapshot, $scope);
        $ttl = $this->ttl();
        Cache::put($key, $body, $ttl);
        Cache::put($key.':rev', $revision, $ttl);
        Cache::put($key.':built', time(), $this->rebuildInterval());

        return ['revision' => $revision, 'scope' => $scope, 'body' => $body];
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
            $lock = Cache::lock($this->key($user).'.lock', 180);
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
                // Another request is already building this entry. Reuse it
                // when it landed; only build if the entry is truly missing.
                $cached = $this->get($user);
                if ($cached === null) {
                    $cached = $this->build($request, $workspace);
                    $this->put($user, $cached);
                }
            }
        }

        $revision = $this->currentRevision();
        $changed = false;
        while ((int) $cached['revision'] < $revision) {
            $delta = $this->changes($request, $workspace, (int) $cached['revision']);
            if (! empty($delta['unchanged'])) {
                break;
            }
            $cached = $this->merge($cached, $delta);
            $changed = true;
            if (empty($delta['more'])) {
                break;
            }
        }
        // Re-encoding the whole workspace on every read only burns CPU.
        if ($changed) {
            $this->put($user, $cached);
        }

        return $cached;
    }

    /** How often a stale warm entry may be rebuilt. */
    private function rebuildInterval(): int
    {
        return max(1, (int) config('workspace.warm_rebuild_minutes', 180)) * 60;
    }

    /** Builds, catches up or re-times the entry for one user without an HTTP request. */
    public function warm(Models\User $user, FrontendWorkspace $workspace): array
    {
        $scope = $this->scopeHash($user);
        $key = $this->keyFor($user, $scope);
        $revision = $this->currentRevision();
        $marker = Cache::get($key.':rev');
        $fresh = $marker !== null && ((int) $marker === $revision || $this->withinGap((int) $marker));
        // A busy shop can cross the gap limit every few minutes. Rebuilding
        // every active user's whole snapshot that often pegs the small server,
        // so a stale entry is only rebuilt once per rebuild interval; until
        // then browsers replay the bounded delta batches on top of it.
        $rebuiltRecently = Cache::has($key.':built');
        if ($marker !== null && $this->logCovers($user, $workspace, (int) $marker, $revision)
            && ($fresh || $rebuiltRecently)) {
            // Keep the stored bytes and just push the expiry forward: the
            // browser replays `?since=` on load, so rebuilding/merging the
            // whole snapshot every 10 minutes only burns CPU and memory.
            if ($this->extend($key)) {
                return ['revision' => (int) $marker];
            }
            $body = Cache::get($key);
            if (is_string($body) && $body !== '') {
                Cache::put($key, $body, $this->ttl());
                Cache::put($key.':rev', (int) $marker, $this->ttl());

                return ['revision' => (int) $marker];
            }
        }
        // Missing, unreachable by the change log, or a scope/permission
        // reset: render the snapshot fresh at the current revision.
        $request = Request::create('/api/v1/frontend/workspace');
        $request->setUserResolver(fn () => $user);
        $built = $this->buildRaw($request, $workspace, $user, $key, $scope);

        return ['revision' => $built['revision']];
    }

    /** Whether `changes($from)` can replay the log up to `$revision`. */
    private function logCovers(Models\User $user, FrontendWorkspace $workspace, int $from, int $revision): bool
    {
        if ($from === $revision) {
            return true;
        }
        if ($from > $revision || ! Schema::hasTable('workspace_changes')) {
            return false;
        }
        $oldest = DB::table('workspace_changes')->min('revision');
        if ($oldest === null || $from < (int) $oldest - 1) {
            return false;
        }
        $scopeKeys = [FrontendWorkspace::key('branches'), FrontendWorkspace::key('warehouses')];
        $resets = [FrontendWorkspace::key('permissions'), FrontendWorkspace::key('userGroups'), FrontendWorkspace::key('users')];
        $branchLimited = $workspace->isBranchLimited($user);
        // A busy shop can log more than DELTA_LIMIT rows in a day; the browser
        // catches those up in bounded batches, so only a real reset/scope
        // change makes keeping the stored bytes unsafe.
        $unsafe = DB::table('workspace_changes')->where('revision', '>', $from)
            ->where(function ($query) use ($scopeKeys, $resets, $branchLimited) {
                $query->where('op', 'reset')->orWhere('collection', '*')
                    ->orWhereIn('collection', $resets);
                if ($branchLimited) {
                    $query->orWhereIn('collection', $scopeKeys);
                }
            });

        return ! $unsafe->exists();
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
     * Streams the snapshot to gzipped wire JSON (camelCase keys) without
     * building a second giant PHP array. Rows are released as they are
     * written, so a 20k-sale workspace stays within PHP's memory limit.
     */
    private function encodeWireGzip(array &$snapshot, string $scope): string
    {
        $initialized = $snapshot['initialized'] ?? true;
        $backend = $snapshot['backend'] ?? 'laravel';
        $revision = (int) ($snapshot['revision'] ?? 0);
        $data = $snapshot['data'] ?? [];
        unset($snapshot);

        $context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 4]);
        $buffer = '{"initialized":'.json_encode($initialized).',"backend":'.json_encode($backend)
            .',"revision":'.$revision.',"scope":'.json_encode($scope).',"data":{';
        if ($context === false) {
            $wire = ConvertCase::keys($data, Str::camel(...));

            return gzencode((string) json_encode([
                'initialized' => $initialized, 'backend' => $backend, 'revision' => $revision,
                'scope' => $scope, 'data' => $wire,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 4);
        }
        $gz = '';
        $flush = function () use (&$buffer, &$gz, $context): void {
            if ($buffer === '') {
                return;
            }
            $chunk = deflate_add($context, $buffer, ZLIB_NO_FLUSH);
            if ($chunk !== false) {
                $gz .= $chunk;
            }
            $buffer = '';
        };
        $append = function (string $text) use (&$buffer, $flush): void {
            $buffer .= $text;
            if (strlen($buffer) >= 262144) {
                $flush();
            }
        };
        $names = [];
        $encode = function (mixed &$value) use (&$encode, $append, &$names): void {
            if (is_array($value)) {
                $isList = array_is_list($value);
                $append($isList ? '[' : '{');
                $first = true;
                while ($value !== []) {
                    $key = array_key_first($value);
                    $item = $value[$key];
                    unset($value[$key]);
                    if (! $first) {
                        $append(',');
                    }
                    $first = false;
                    if (! $isList) {
                        if (is_string($key) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $key)) {
                            $key = $names[$key] ??= Str::camel($key);
                        }
                        $append(json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).':');
                    }
                    $encode($item);
                }
                $append($isList ? ']' : '}');

                return;
            }
            $append(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        };

        $firstKey = true;
        while ($data !== []) {
            $key = array_key_first($data);
            $value = $data[$key];
            unset($data[$key]);
            if (! $firstKey) {
                $append(',');
            }
            $firstKey = false;
            $encodedKey = $key;
            $encode($encodedKey);
            $append(':');
            $encode($value);
        }
        $append('}}');
        $final = deflate_add($context, $buffer, ZLIB_FINISH);
        $buffer = '';
        if ($final !== false) {
            $gz .= $final;
        }

        return $gz;
    }

    /**
     * What other tabs ask for: the rows saved after their revision. Replies in
     * the same shape as a patched commit (data / removed / full), filtered by
     * the same permissions and branch limits as a full snapshot, because every
     * row is re-read through it. An unreachable revision (pruned log, restored
     * database) gets the whole workspace once with `reset`.
     */
    public function changes(Request $request, FrontendWorkspace $workspace, int $since, bool $withResetData = true): array
    {
        return DB::transaction(function () use ($request, $workspace, $since, $withResetData) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $revision = $this->currentRevision();
            if ($since === $revision) {
                return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'unchanged' => true];
            }
            $scope = $this->scopeHash($request->user());
            // HTTP callers ask for `reload` instead of materializing the whole
            // workspace here: the controller serves the pre-rendered gzip
            // snapshot, avoiding a second giant array copy in ConvertCase.
            $reset = fn () => $withResetData
                ? ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision,
                    'scope' => $scope, 'reset' => true, 'data' => $workspace->snapshot($request)['data']]
                : ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision,
                    'scope' => $scope, 'reset' => true, 'reload' => true];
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
            // Read one bounded batch of the log. A busy shop can easily have
            // more than a few thousand rows since the browser's cached
            // revision; resetting there sent every sale again on login. The
            // answer names the revision it reached and `more` asks the browser
            // to fetch the next batch.
            $limit = self::DELTA_LIMIT;
            $tooFar = DB::table('workspace_changes')->where('revision', '>', $since)
                ->orderBy('revision')->orderBy('id')
                ->offset($limit * self::RESET_AFTER_BATCHES)->limit(1)
                ->get(['id']);
            if ($tooFar->isNotEmpty()) {
                return $reset();
            }
            $probe = DB::table('workspace_changes')->where('revision', '>', $since)
                ->orderBy('revision')->orderBy('id')->limit($limit + 1)
                ->get(['id', 'revision', 'collection', 'row_id', 'op']);
            $cutoff = null;
            if ($probe->count() > $limit) {
                $cutoff = (int) $probe[$limit - 1]->revision;
                // Include every row of the cutoff revision so one save is
                // never split between two answers.
                $log = DB::table('workspace_changes')->where('revision', '>', $since)
                    ->where('revision', '<=', $cutoff)->orderBy('revision')->orderBy('id')
                    ->get(['id', 'revision', 'collection', 'row_id', 'op']);
            } else {
                $log = $probe;
            }
            $processedRevision = $cutoff !== null ? min($cutoff, $revision) : $revision;
            $more = $processedRevision < $revision;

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

            $answer = ['initialized' => true, 'backend' => 'laravel', 'revision' => $processedRevision,
                'delta' => true, 'since' => $since, 'scope' => $scope, 'data' => $patched,
                'removed' => $removed, 'full' => $full];
            if ($more) {
                $answer['more'] = true;
            }

            return $answer;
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
