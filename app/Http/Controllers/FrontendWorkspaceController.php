<?php

namespace App\Http\Controllers;

use App\Models;
use App\Services\FrontendWorkspace;
use App\Services\WorkspaceSnapshotCache;
use App\Support\Images;
use App\Support\Resources;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Atomic adapter from existing browser collections to permission-checked API commands. */
class FrontendWorkspaceController extends Controller
{
    public function __construct(private readonly WorkspaceSnapshotCache $snapshots) {}

    public function show(Request $request, FrontendWorkspace $workspace)
    {
        // A retry after a conflict only needs the current revision; fetching
        // every collection to learn one number made each 409 expensive.
        if ($request->boolean('meta')) {
            $payload = ['initialized' => true, 'backend' => 'laravel',
                'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'),
                // Lets the browser reject a cached snapshot that belongs to
                // another login, group, branch or permission set.
                'scope' => $this->snapshots->scopeHash($request->user())];

            return response()->json($payload)->withHeaders([
                'X-Workspace-Revision' => (string) $payload['revision'],
                'X-Workspace-Scope' => $payload['scope'],
            ]);
        }
        // A tab that already holds revision N asks only what was saved since:
        // the change log answers with those rows, not every collection.
        if ($request->filled('since')) {
            return $this->changes($request, $workspace, (int) $request->query('since'));
        }
        // Browsers poll with the revision they already have; when nothing was
        // saved since, answer at once instead of rebuilding every collection.
        if ($request->filled('revision')) {
            $revision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
            if ($revision === (int) $request->query('revision')) {
                return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'unchanged' => true];
            }
        }

        // The whole snapshot is the expensive read (the owner's ~1.2 MB of
        // history took ~12 s to build), so it is built once per user and
        // permission/branch scope and replayed forward from the change log.
        $snapshot = $this->cached($request, $workspace);
        $snapshot['scope'] = $this->snapshots->scopeHash($request->user());

        // The Next.js proxy streams this response and builds its ETag from
        // these headers without parsing the 25 MB body.
        return response()->json($snapshot)->withHeaders([
            'X-Workspace-Revision' => (string) $snapshot['revision'],
            'X-Workspace-Scope' => $snapshot['scope'],
        ]);
    }

    /**
     * Full snapshots are rebuilt from every collection, so keep one per user
     * and catch it up from the change log on later reads: the answer still
     * carries the current revision, like a fresh build would. The key never
     * uses the role alone — the snapshot carries the user's own rows (own
     * users row, own registers, own-sales filter, suspended sales).
     */
    private function cached(Request $request, FrontendWorkspace $workspace): array
    {
        $user = $request->user();
        $cached = $this->snapshots->get($user);
        if ($cached === null) {
            $lock = Cache::lock($this->snapshots->key($user).'.lock', 30);
            try {
                $cached = $lock->block(10, function () use ($user, $request, $workspace) {
                    $cached = $this->snapshots->get($user);
                    if ($cached === null) {
                        $cached = $this->snapshots->build($request, $workspace);
                        $this->snapshots->put($user, $cached);
                    }

                    return $cached;
                });
            } catch (LockTimeoutException) {
                // A slow build must never turn a login into an error: build
                // beside the lock holder and share the result after this.
                $cached = $this->snapshots->build($request, $workspace);
                $this->snapshots->put($user, $cached);

                return $cached;
            }
        }

        $revision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
        if ($revision === $cached['revision']) {
            return $cached;
        }
        $cached = $this->merge($cached, $this->changes($request, $workspace, $cached['revision']));
        $this->snapshots->put($user, $cached);

        return $cached;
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
     * What other tabs ask for: the rows saved after their revision. Replies in
     * the same shape as a patched commit (data / removed / full), filtered by
     * the same permissions and branch limits as a full snapshot, because every
     * row is re-read through it. An unreachable revision (pruned log, restored
     * database) gets the whole workspace once with `reset`.
     */
    private function changes(Request $request, FrontendWorkspace $workspace, int $since): array
    {
        return DB::transaction(function () use ($request, $workspace, $since) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $revision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
            if ($since === $revision) {
                return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'unchanged' => true];
            }
            $scope = $this->snapshots->scopeHash($request->user());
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
            }
            $patched = [];
            foreach ($patchedIds as $key => $byId) {
                $rows = $snapshot[$key] ?? [];
                if ($rows) {
                    $patched[$key] = $rows;
                }
                // An updated row that this reader may not see (it moved to
                // another branch or out of scope) is gone for them: name it in
                // `removed` so their tab and cached snapshot drop the stale row.
                if (! $workspace->canSeeKey($request->user(), $key)) {
                    continue;
                }
                $visible = [];
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['id'])) {
                        $visible[(string) $row['id']] = true;
                    }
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

    public function commit(Request $request, FrontendWorkspace $workspace)
    {
        // The browser sends the rows it changed (`ops`); the first import and
        // older saved outboxes send whole collections (`changes`).
        $input = $request->validate(['id' => 'required|uuid', 'revision' => 'required|integer|min:0',
            'changes' => 'sometimes|array', 'ops' => 'sometimes|array', 'ops.*' => 'array',
            // A browser that knows how to merge asks for just the touched
            // collections; older open tabs keep receiving the whole workspace.
            'partial' => 'sometimes|boolean',
            // A browser that merges rows by id asks for just those rows back.
            'patch' => 'sometimes|boolean']);
        abort_if(! isset($input['changes']) && ! isset($input['ops']), 422, 'A commit needs changes or ops.');

        // Hash the browser's payload before inline photos get new R2 URLs, so
        // a retried commit keeps the same idempotency hash.
        $hash = hash('sha256', json_encode($input));
        $storedPaths = [];
        $currentRevision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
        $alreadyCommitted = DB::table('workspace_commits')->where('id', $input['id'])->exists();
        if (! $alreadyCommitted && $currentRevision === (int) $input['revision']) {
            $storedPaths = $this->storeInlineProductImages($request, $input);
        }

        try {
            $outcome = DB::transaction(function () use ($request, $workspace, $input, $hash) {
            $revision = DB::table('workspace_revisions')->where('id', 1)->lockForUpdate()->value('revision');
            if ($prior = DB::table('workspace_commits')->where('id', $input['id'])->first()) {
                abort_unless($prior->user_id === $request->user()->id && hash_equals($prior->payload_hash, $hash), 409, 'Commit ID has already been used.');

                return ['revision' => (int) $revision, 'plan' => ['type' => 'full']];
            }
            abort_unless((int) $revision === $input['revision'], 409, 'Another device changed the data. Reload and reconcile pending work.');
            // Mobile settings live on /settings/mobile, never in the workspace.
            // Older tabs and saved outboxes may still send the key; ignore it
            // so one stale key cannot wedge their whole sync queue.
            if (isset($input['changes']) && is_array($input['changes'])) {
                unset($input['changes']['choronai-mobile-settings-v1']);
                if (! $input['changes']) {
                    unset($input['changes']);
                }
            }
            if (isset($input['ops']) && is_array($input['ops'])) {
                unset($input['ops']['choronai-mobile-settings-v1']);
                if (! $input['ops']) {
                    unset($input['ops']);
                }
            }
            $changes = $input['changes'] ?? [];
            // Only the collections in this commit can change, so only those are
            // rebuilt: a POS sale used to rebuild (and return) all ~20 of them.
            $touched = array_values(array_unique([
                ...array_keys($changes), ...array_keys($input['ops'] ?? []),
            ]));
            // Row patches name their rows, so read back only those instead of
            // every sale the shop ever made (see FrontendWorkspace::snapshot).
            $idsByKey = [];
            foreach ($input['ops'] ?? [] as $key => $ops) {
                if (array_key_exists('rows', $ops)) {
                    $idsByKey[$key] = array_values(array_unique(array_map('strval', [
                        ...array_column($ops['rows']['upsert'] ?? [], 'id'),
                        ...($ops['rows']['remove'] ?? []),
                    ])));
                }
            }
            $before = $touched ? $workspace->snapshot($request, $touched, $idsByKey)['data'] : [];
            // Stock documents and sales write stock_movements; remembering the
            // newest id says exactly which products this commit's commands
            // moved, without comparing the whole catalog before and after.
            $movementMark = (int) DB::table('stock_movements')->max('id');
            foreach ($input['ops'] ?? [] as $key => $ops) {
                abort_unless(array_key_exists($key, $before), 422, 'Unknown workspace collection.');
                $changes[$key] = $this->replay($before[$key], is_array($ops) ? $ops : []);
            }
            foreach ($changes as $key => $value) {
                abort_unless(array_key_exists($key, $before), 422, 'Unknown workspace collection.');
                if (is_array($before[$key]) && array_is_list($before[$key]) && str_ends_with($key, '-v1')
                    && ! str_contains($key, 'settings') && ! str_contains($key, 'permissions')) {
                    abort_unless(is_array($value) && array_is_list($value), 422, 'Expected a collection of rows.');
                    $ids = array_column($value, 'id');
                    abort_unless(count($ids) === count($value) && count(array_unique($ids)) === count($ids), 422, 'Every row needs a unique ID.');
                }
            }
            // A row patch is answered and logged row by row. Remember the
            // side rows (points, balances, ledger, returns) and stock products
            // this commit can touch before the services rewrite them.
            $rowPatch = ! isset($input['changes']);
            $sideBefore = [];
            $preStockProducts = [];
            $prePriceIds = [];
            if ($rowPatch) {
                $saleReturnsKey = FrontendWorkspace::key('saleReturns');
                $returnSaleIds = [];
                if (in_array($saleReturnsKey, $touched, true)) {
                    foreach ($changes[$saleReturnsKey] ?? [] as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        if (! empty($row['sale_id'])) {
                            $returnSaleIds[] = (string) $row['sale_id'];
                        } elseif (! empty($row['reference_to'])) {
                            $id = Models\Sale::where('reference', $row['reference_to'])->value('id');
                            if ($id) {
                                $returnSaleIds[] = (string) $id;
                            }
                        }
                    }
                }
                $sideBefore = $this->sideEffectState($idsByKey, $returnSaleIds);
                $salesKey = FrontendWorkspace::key('sales');
                $saleIdsForStock = [];
                if (in_array($salesKey, $touched, true)) {
                    foreach ($this->delta($before, $changes, $salesKey) as [$old, $row]) {
                        if ($row === null || ($old && ! $this->same($old, $row, ['items', 'warehouse']))) {
                            if ($old && isset($old['id'])) {
                                $saleIdsForStock[] = (string) $old['id'];
                            }
                        }
                    }
                }
                $preStockProducts = $this->stockProductsFor($idsByKey, $saleIdsForStock);
                $catalogKey = 'choronai-next-catalog-v1';
                if (in_array($catalogKey, $touched, true)) {
                    $prePriceIds = $this->priceChangeIds($idsByKey[$catalogKey] ?? []);
                }
            }
            $branchRenames = [];
            foreach ($this->delta($before, $changes, FrontendWorkspace::key('branches')) as [$old, $new]) {
                if ($old && $new) {
                    $oldName = trim((string) ($old['name'] ?? ''));
                    $newName = trim((string) ($new['name'] ?? ''));
                    if ($oldName !== '' && $newName !== '' && $oldName !== $newName) {
                        $branchRenames[mb_strtolower($oldName)] = $newName;
                    }
                }
            }
            $cascadedUserIds = [];
            if ($branchRenames) {
                $cascadedUserIds = DB::table('users')
                    ->where(function ($query) use ($branchRenames) {
                        foreach (array_keys($branchRenames) as $oldName) {
                            $query->orWhereRaw('LOWER(TRIM(branch)) = ?', [$oldName]);
                        }
                    })
                    ->where('username', 'not like', '%#deleted#%')
                    ->pluck('id')->map(fn ($id) => (string) $id)->all();
                $usersKey = FrontendWorkspace::key('users');
                foreach ($changes[$usersKey] ?? [] as $index => $userRow) {
                    if (! is_array($userRow) || ! isset($userRow['branch'])) {
                        continue;
                    }
                    $branchKey = mb_strtolower(trim((string) $userRow['branch']));
                    if (isset($branchRenames[$branchKey])) {
                        $changes[$usersKey][$index]['branch'] = $branchRenames[$branchKey];
                    }
                }
            }
            // Referenced lists are saved before business commands. Derived balances are
            // never accepted: the stock, sale and reward services calculate those.
            foreach (Resources::all() as $path => [, , , $rules]) {
                $name = Str::camel(str_replace('-', '_', $path));
                $this->rows($request, $before, $changes, FrontendWorkspace::key($name), $path, array_keys($rules));
            }
            // after branches and warehouses are saved; only for users who may edit them
            $linked = ['warehouses' => [], 'branches' => []];
            if ($request->user()->hasPermission('settings.edit')) {
                $linked = $this->linkBranches($changes);
            }
            $this->rows($request, $before, $changes, FrontendWorkspace::key('userGroups'), 'user-groups', ['name', 'description']);
            // Users sync without their password: it is set through
            // PUT users/{user}/password and never enters a collection.
            $this->rows($request, $before, $changes, FrontendWorkspace::key('users'), 'users', ['first_name', 'last_name', 'username', 'email', 'phone', 'gender', 'branch', 'group_id', 'status']);
            $productFields = ['sku', 'plu_code', 'name', 'type', 'category', 'sub_category', 'brand', 'unit', 'sale_unit', 'purchase_unit', 'price', 'cost', 'additional', 'alert_quantity', 'promotion', 'image', 'gallery', 'custom_fields', 'details', 'invoice_details', 'combo_items', 'suppliers', 'prices'];
            $this->rows($request, $before, $changes, 'choronai-next-catalog-v1', 'products', $productFields);
            $registerKey = FrontendWorkspace::key('registers');
            foreach ($this->delta($before, $changes, $registerKey) as [$old, $row]) {
                abort_unless($row, 409, 'Registers cannot be deleted.');
                if (! $old) {
                    $this->call($request, 'POST', 'registers/open', [
                        'id' => $row['id'], 'warehouse_id' => $this->warehouse($row),
                        'cash_in_hand' => (int) round($row['cash_in_hand'] ?? 0), 'open_note' => $row['open_note'] ?? null,
                        'opened_at' => $row['opened_at'],
                    ]);
                }
            }
            foreach (['stockReceives' => 'receives', 'stockIssues' => 'issues', 'adjustments' => 'adjustments'] as $name => $path) {
                foreach ($this->delta($before, $changes, FrontendWorkspace::key($name)) as [$old, $row]) {
                    if (! $row) {
                        $this->call($request, 'DELETE', "stock/{$path}/{$old['id']}");

                        continue;
                    }
                    // "Report short" on a transfer: the rest goes back to the sender.
                    if (! $old && ! empty($row['short_of'])) {
                        $this->call($request, 'POST', 'stock/issues/'.$row['short_of'].'/short', $row);

                        continue;
                    }
                    if (! $old && ! empty($row['transfer_id'])) {
                        $this->call($request, 'POST', 'stock/issues/'.$row['transfer_id'].'/receive', $row);

                        continue;
                    }
                    $body = collect($row)->only(['id', 'date', 'reference', 'supplier', 'note', 'attachment', 'items'])->all();
                    $body['warehouse_id'] = $this->warehouse($row);
                    if ($path === 'issues') {
                        $body['to_warehouse_id'] = Models\Warehouse::where('name', $row['to_warehouse'] ?? '')->value('id');
                        // Issues start pending; Accept below moves the stock.
                        $body['status'] = 'pending';
                    }
                    if ($path === 'receives') {
                        // Line types belong to adjustments only.
                        $body['items'] = array_map(fn ($item) => collect($item)->except('type')->all(), $body['items'] ?? []);
                    }
                    $status = $row['status'] ?? '';
                    $oldStatus = $old['status'] ?? 'pending';
                    // Only pending documents can change; the browser also rewrites
                    // statuses after a transfer receipt, which Laravel already did.
                    $editable = ! $old || $oldStatus === 'pending' || $path === 'receives';
                    if ($editable && (! $old || ! $this->same($old, $row, ['date', 'reference', 'supplier', 'note', 'attachment', 'items', 'warehouse', 'to_warehouse']))) {
                        $this->call($request, $old ? 'PUT' : 'POST', 'stock/'.$path.($old ? '/'.$row['id'] : ''), $body);
                    }
                    if ($path !== 'receives' && $oldStatus === 'pending' && $status !== 'pending') {
                        $action = $status === 'rejected' ? 'reject' : ($path === 'adjustments' ? 'approve' : 'accept');
                        // "received" here means the receiving branch accepted its
                        // own transfer; accept() then dispatches and receives it.
                        if ($status === 'rejected' || in_array($status, ['approved', 'accepted', 'dispatched', 'completed', 'received'], true)) {
                            // Pass the intended status so accept() knows whether
                            // to receive the transfer in one step or only dispatch.
                            $this->call($request, 'POST', "stock/{$path}/{$row['id']}/{$action}", ['status' => $status]);
                        }
                    }
                }
            }
            foreach ($this->delta($before, $changes, FrontendWorkspace::key('sales')) as [$old, $row]) {
                if (! $row) {
                    // A removed sale: admins/owners may delete it (route permission
                    // sales.delete / sales.cancel). The service undoes its stock,
                    // points, payments and any linked returns.
                    abort_unless($old, 409, 'Unknown sale.');
                    $this->call($request, 'DELETE', "sales/{$old['id']}");

                    continue;
                }
                if ($old) {
                    // The form changes the warehouse *name*; the row's stored
                    // warehouse_id still points at the old one, so resolve it
                    // by name first.
                    $warehouseId = Models\Warehouse::where('name', $row['warehouse'] ?? '')->value('id')
                        ?? $row['warehouse_id'] ?? null;
                    // datetime-local drops seconds: compare to the minute so a
                    // save that does not touch the date keeps its exact time.
                    $dateChanged = isset($row['date'], $old['date'])
                        && Carbon::parse($row['date'])->format('Y-m-d H:i') !== Carbon::parse($old['date'])->format('Y-m-d H:i');
                    $changed = ! $this->same($old, $row, ['items', 'warehouse', 'customer', 'discount', 'shipping', 'order_tax'])
                        || ! $this->same($old, $row, ['reference', 'document'])
                        || $dateChanged;
                    if ($changed) {
                        // The owner and groups with sales.edit may re-cut a
                        // posted sale, including its date, reference, warehouse
                        // and attachment; the API refuses everyone else.
                        $body = [
                            ...collect($row)->only(['items', 'order_tax', 'discount', 'shipping', 'note'])->all(),
                            // Money is whole riel; a percentage discount/tax can
                            // arrive fractional, so round before the integer rules.
                            'order_tax' => (int) round($row['order_tax'] ?? 0),
                            'discount' => (int) round($row['discount'] ?? 0),
                            'shipping' => (int) round($row['shipping'] ?? 0),
                            'reference' => $row['reference'] ?? $old['reference'],
                            'attachment' => (string) ($row['document'] ?? $row['attachment'] ?? ''),
                            'customer_id' => $row['customer_id'] ?? Models\Customer::where('name', $row['customer'] ?? '')->value('id'),
                            'member_card_no' => $row['member_card'] ?? null,
                            'payment' => [
                                'method' => $row['payment_method'] ?? 'Cash',
                                'tendered_riel' => (int) ($row['tendered'] ?? $row['paid'] ?? 0),
                                'round' => (bool) ($row['round_cash'] ?? $old['round_cash'] ?? true),
                            ],
                            'payments' => collect($row['payments'] ?? [])->map(fn ($part) => [
                                'method' => $part['method'], 'amount' => (int) $part['amount'],
                            ])->all(),
                        ];
                        if ($warehouseId) {
                            $body['warehouse_id'] = $warehouseId;
                        }
                        if ($dateChanged) {
                            $body['date'] = $row['date'];
                        }
                        $this->call($request, 'PUT', "sales/{$row['id']}", $body);

                        continue;
                    }
                    // Payments added later (Sales → Add Payment).
                    $known = collect($old['payments'] ?? [])->pluck('id')->map(fn ($id) => (string) $id)->all();
                    $oldMethods = collect($old['payments'] ?? [])->keyBy(fn ($p) => (string) $p['id']);
                    foreach ($row['payments'] ?? [] as $payment) {
                        if (! in_array((string) $payment['id'], $known, true) && (int) ($payment['amount'] ?? 0) > 0) {
                            $this->call($request, 'POST', "sales/{$row['id']}/payments", [
                                'method' => $payment['method'], 'amount' => (int) $payment['amount'], 'paid_at' => $payment['date'] ?? null,
                            ]);

                            continue;
                        }
                        // The method of an existing payment was corrected (Sales →
                        // View Payments): Cash → QR, … The amount is untouched.
                        $prior = $oldMethods->get((string) $payment['id']);
                        if ($prior && ($prior['method'] ?? null) !== ($payment['method'] ?? null)) {
                            $this->call($request, 'PATCH', "sales/{$row['id']}/payments/{$payment['id']}", [
                                'method' => $payment['method'],
                            ]);
                        }
                    }

                    continue;
                }
                $this->call($request, 'POST', 'sales', [
                    ...collect($row)->only(['id', 'reference', 'date', 'items', 'note'])->all(),
                    // Money is whole riel; a percentage discount/tax can arrive
                    // fractional, so round before the integer validation rules.
                    'order_tax' => (int) round($row['order_tax'] ?? 0),
                    'discount' => (int) round($row['discount'] ?? 0),
                    'shipping' => (int) round($row['shipping'] ?? 0),
                    'customer_id' => $row['customer_id'] ?? Models\Customer::where('name', $row['customer'] ?? '')->value('id'),
                    'member_card_no' => $row['member_card'] ?? null,
                    'payment' => [
                        'method' => $row['payment_method'] ?? 'Cash',
                        'tendered_riel' => (int) ($row['tendered'] ?? $row['paid'] ?? 0),
                        'round' => (bool) ($row['round_cash'] ?? true),
                    ],
                    'payments' => collect($row['payments'] ?? [])->map(fn ($part) => [
                        'method' => $part['method'], 'amount' => (int) $part['amount'],
                    ])->all(),
                ]);
            }
            foreach ($this->delta($before, $changes, FrontendWorkspace::key('saleReturns')) as [$old, $row]) {
                abort_unless($row && ! $old, 409, 'Posted returns cannot be edited or deleted.');
                $this->call($request, 'POST', 'sale-returns', [
                    ...collect($row)->only(['id', 'date', 'items', 'note', 'restock', 'refund_method', 'shipping', 'surcharge'])->all(),
                    'sale_id' => Models\Sale::where('reference', $row['reference_to'] ?? '')->value('id'),
                    'warehouse_id' => $this->warehouse($row),
                ]);
            }
            foreach ($this->delta($before, $changes, FrontendWorkspace::key('rewardLedger')) as [$old, $row]) {
                if ($old || ! $row || ($row['kind'] ?? '') !== 'redeem') {
                    continue; // Earn and return entries are produced by the services.
                }
                $rewardId = $row['reward_id'] ?? Models\ProductReward::where('code', $row['reference'] ?? '')->value('id');
                $this->call($request, 'POST', 'member-cards/'.$row['card_id'].'/redeem', [
                    'id' => $row['id'], 'reward_id' => $rewardId, 'warehouse_id' => $this->warehouse($row),
                ]);
            }
            $this->rows($request, $before, $changes, FrontendWorkspace::key('suspendedSales'), 'suspended-sales', ['items', 'adjustments', 'total', 'note', 'warehouse_id', 'customer_id']);
            foreach ($this->delta($before, $changes, $registerKey) as [$old, $row]) {
                if ($row && ($row['status'] ?? '') === 'closed' && ($old['status'] ?? '') !== 'closed') {
                    // The browser counts riel and dollars together in counted_total (riel).
                    $this->call($request, 'POST', 'registers/'.$row['id'].'/close', [
                        'counted_riel' => (int) round($row['counted_total'] ?? 0), 'counted_usd' => 0,
                        'card_slips' => (int) ($row['card_slips'] ?? 0), 'note' => $row['note'] ?? null,
                        'closed_at' => $row['closed_at'] ?? null,
                    ]);
                }
            }
            foreach (['system', 'pos', 'scale'] as $scope) {
                $key = 'choronai-'.$scope.'-settings-v1';
                if (isset($changes[$key])) {
                    $this->call($request, 'PUT', 'settings/'.$scope, $changes[$key]);
                }
            }
            if (array_key_exists('choronai-logo-v1', $changes)) {
                $this->call($request, 'PUT', 'settings/system', ['logo' => $changes['choronai-logo-v1']]);
            }
            foreach ($changes[FrontendWorkspace::key('permissions')] ?? [] as $id => $permissions) {
                if (($before[FrontendWorkspace::key('permissions')][$id] ?? []) != $permissions) {
                    $this->call($request, 'PUT', 'user-groups/'.$id.'/permissions', ['permissions' => array_keys(array_filter($permissions))]);
                }
            }
            $salesKey = FrontendWorkspace::key('sales');
            $saleReturnsKey = FrontendWorkspace::key('saleReturns');
            $catalogKey = 'choronai-next-catalog-v1';
            $side = [];
            if ($rowPatch && $touched) {
                $side = $this->sideEffectChanges($sideBefore, $this->sideEffectState($idsByKey, $returnSaleIds ?? []));
                // Linking a branch rewrites its warehouse row and the old
                // branch's derived warehouse label; return and log both.
                foreach ($linked['warehouses'] as $id) {
                    $side[FrontendWorkspace::key('warehouses')]['upsert'][] = $id;
                }
                foreach ($linked['branches'] as $id) {
                    $side[FrontendWorkspace::key('branches')]['upsert'][] = $id;
                }
                // A refund is saved under a server id; the browser's temporary
                // row id is not a stored row.
                $returnIds = array_map('strval', $idsByKey[$saleReturnsKey] ?? []);
                if ($returnIds) {
                    $storedReturnIds = DB::table('sale_returns')->whereIn('id', $returnIds)
                        ->pluck('id')->map(fn ($id) => (string) $id)->all();
                    foreach (array_diff($returnIds, $storedReturnIds) as $missing) {
                        $side[$saleReturnsKey]['remove'] = array_values(array_unique([
                            ...($side[$saleReturnsKey]['remove'] ?? []), $missing,
                        ]));
                    }
                }
                $movers = [$salesKey, $saleReturnsKey, FrontendWorkspace::key('stockReceives'),
                    FrontendWorkspace::key('stockIssues'), FrontendWorkspace::key('adjustments'),
                    FrontendWorkspace::key('rewardLedger')];
                $postProducts = array_intersect($movers, $touched)
                    ? DB::table('stock_movements')->where('id', '>', $movementMark)
                        ->distinct()->pluck('product_id')->map(fn ($id) => (string) $id)->all()
                    : [];
                $productIds = array_values(array_unique([...$preStockProducts, ...$postProducts]));
                if ($productIds) {
                    $side[$catalogKey]['upsert'] = array_values(array_unique([
                        ...($side[$catalogKey]['upsert'] ?? []), ...$productIds,
                    ]));
                }
                if (in_array($catalogKey, $touched, true)) {
                    $newPrices = array_values(array_diff(
                        $this->priceChangeIds($idsByKey[$catalogKey] ?? []),
                        $prePriceIds
                    ));
                    if ($newPrices) {
                        $side['choronai-next-price-history-v1']['upsert'] = array_values(array_unique([
                            ...($side['choronai-next-price-history-v1']['upsert'] ?? []), ...$newPrices,
                        ]));
                    }
                }
                // Accepting a transfer makes its receipt on the server under an
                // id the browser never sent; return it to this tab too.
                $issuesKey = FrontendWorkspace::key('stockIssues');
                if (in_array($issuesKey, $touched, true)) {
                    $issueIds = array_map('strval', $idsByKey[$issuesKey] ?? []);
                    if ($issueIds) {
                        $receiptIds = DB::table('stock_documents')->where('kind', 'receive')
                            ->where(fn ($q) => $q->whereIn('transfer_id', $issueIds)->orWhereIn('short_of', $issueIds))
                            ->pluck('id')->map(fn ($id) => (string) $id)->all();
                        if ($receiptIds) {
                            $receivesKey = FrontendWorkspace::key('stockReceives');
                            $side[$receivesKey]['upsert'] = array_values(array_unique([
                                ...($side[$receivesKey]['upsert'] ?? []), ...$receiptIds,
                            ]));
                        }
                    }
                }
            }
            // Master labels are copied into documents and lookups. Return the
            // rows pointing at an edited warehouse/branch/customer/user/group
            // so cached snapshots and open tabs show the new name.
            foreach ($this->masterDependents($before, $changes, $linked) as $key => $ids) {
                foreach ($ids as $id) {
                    $side[$key]['upsert'][] = $id;
                }
            }
            foreach ($cascadedUserIds as $id) {
                $side[FrontendWorkspace::key('users')]['upsert'][] = $id;
            }
            foreach ($side as $key => $ops) {
                $side[$key]['upsert'] = array_values(array_unique(array_map('strval', $ops['upsert'] ?? [])));
                $side[$key]['remove'] = array_values(array_filter(
                    array_unique(array_map('strval', $ops['remove'] ?? [])),
                    fn ($id) => ! in_array($id, $side[$key]['upsert'], true)
                ));
                if (! $side[$key]['upsert'] && ! $side[$key]['remove']) {
                    unset($side[$key]);
                }
            }
            DB::table('workspace_revisions')->where('id', 1)->increment('revision');
            DB::table('workspace_commits')->insert(['id' => $input['id'], 'user_id' => $request->user()->id,
                'payload_hash' => $hash, 'revision' => $revision + 1, 'created_at' => now()]);
            // Same transaction as the revision bump: a reader that sees the new
            // revision always sees its log, and a duplicate commit returned
            // above never logs twice.
            $this->logChanges($input, $touched, $movementMark, $revision + 1, $side);

            // Send back only what this commit can have changed; the browser
            // merges those collections and keeps the rest. Other deletes still
            // get every collection, because the service can undo rows in
            // collections the browser did not send.
            $removes = collect($input['ops'] ?? [])->contains(fn ($ops) => ! empty($ops['rows']['remove']));
            // A deleted sale is answered like a saved one: the rows it removed,
            // what a sale moves (points, ledger, returns) and the menu's stock
            // rows. Deleting one sale rewrote the shop's whole history for the
            // deleting tab (~10 s on 5,800 sales).
            $saleDelete = $removes && in_array($salesKey, $touched, true);
            $scopeMoved = $workspace->isBranchLimited($request->user())
                && array_intersect($touched, [FrontendWorkspace::key('branches'), FrontendWorkspace::key('warehouses')]);
            // A browser that merges rows by id gets just the rows it wrote
            // and the side rows its commands moved. The answer is built after
            // the transaction commits, so the revision lock is held only for
            // the writes themselves, not for building the snapshot.
            if (($input['patch'] ?? false) && ! $scopeMoved && ! isset($input['changes']) && (! $removes || $saleDelete) && $touched) {
                $plan = ['type' => 'patched', 'touched' => $touched, 'idsByKey' => $idsByKey, 'side' => $side];
            } else {
                $changed = ! empty($input['partial']) && ! $scopeMoved && ! isset($input['changes']) && (! $removes || $saleDelete) && $touched
                    ? $touched : null;
                if ($changed) {
                    // An older merging tab still receives the side collections whole.
                    if (in_array($salesKey, $changed, true)) {
                        $changed = [...$changed, FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers'),
                            FrontendWorkspace::key('rewardLedger'), $saleReturnsKey];
                    } elseif (in_array($saleReturnsKey, $changed, true)) {
                        $changed = [...$changed, $salesKey, FrontendWorkspace::key('memberCards'),
                            FrontendWorkspace::key('customers'), FrontendWorkspace::key('rewardLedger')];
                    } elseif (in_array(FrontendWorkspace::key('rewardLedger'), $changed, true)) {
                        $changed = [...$changed, FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers')];
                    }
                    $changed = array_values(array_unique([...$changed, ...array_keys($side)]));
                }
                $plan = $changed ? ['type' => 'partial', 'changed' => $changed] : ['type' => 'full'];
            }

            return ['revision' => $revision + 1, 'plan' => $plan];
            });
        } catch (\Throwable $exception) {
            // A rejected commit must not leave the photos it uploaded behind.
            foreach ($storedPaths as $path) {
                try {
                    Images::delete($path);
                } catch (\Throwable) {
                    // Best effort: the commit error is the one to report.
                }
            }
            throw $exception;
        }

        return $this->respondAfterCommit($request, $workspace, $outcome['plan'], (int) $outcome['revision']);
    }

    /**
     * Moves base64 product photos to R2 before the commit takes the revision
     * lock, so the storage round trip never blocks other devices' writes.
     */
    private function storeInlineProductImages(Request $request, array &$input): array
    {
        $user = $request->user();
        if (! $user || (! $user->hasPermission('products.add') && ! $user->hasPermission('products.edit'))) {
            return [];
        }
        $storedPaths = [];
        $store = function (mixed $value) use (&$storedPaths): ?string {
            if (! is_string($value) || ! str_starts_with($value, 'data:image/')) {
                return null;
            }
            try {
                $path = Images::storeDataUrl($value, 'products');
            } catch (\Throwable $exception) {
                report($exception);

                return null;
            }
            if (! $path) {
                return null;
            }
            $storedPaths[] = $path;

            return Images::browserUrl($path);
        };
        $convertRow = function (mixed $row) use ($store): mixed {
            if (! is_array($row)) {
                return $row;
            }
            if (array_key_exists('image', $row) && ($url = $store($row['image'])) !== null) {
                $row['image'] = $url;
            }
            if (isset($row['gallery']) && is_array($row['gallery'])) {
                $row['gallery'] = array_map(fn ($value) => $store($value) ?? $value, $row['gallery']);
            }

            return $row;
        };
        $key = 'choronai-next-catalog-v1';
        if (isset($input['ops'][$key]['rows']['upsert']) && is_array($input['ops'][$key]['rows']['upsert'])) {
            $input['ops'][$key]['rows']['upsert'] = array_map($convertRow, $input['ops'][$key]['rows']['upsert']);
        }
        if (isset($input['changes'][$key]) && is_array($input['changes'][$key])) {
            $input['changes'][$key] = array_map($convertRow, $input['changes'][$key]);
        }

        return $storedPaths;
    }

    /** Builds the commit's answer from the state at its own revision. */
    private function respondAfterCommit(Request $request, FrontendWorkspace $workspace, array $plan, int $expectedRevision): array
    {
        return DB::transaction(function () use ($request, $workspace, $plan, $expectedRevision) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $current = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
            // A write landed between commit and answer: a full snapshot keeps
            // this reader from skipping that newer revision.
            if ($current !== $expectedRevision) {
                return $workspace->snapshot($request);
            }
            if ($plan['type'] === 'patched') {
                return $this->patched($request, $workspace, $plan['touched'], $plan['idsByKey'], $plan['side']);
            }
            if ($plan['type'] === 'partial') {
                $snapshot = $workspace->snapshot($request, $plan['changed']);
                $snapshot['partial'] = true;

                return $snapshot;
            }

            return $workspace->snapshot($request);
        });
    }

    /**
     * Writes the commit's changes to workspace_changes so other tabs can fetch
     * only them. Rows come from the browser's ops; what a sale moves (points,
     * balances, ledger, returns), branch links and the affected products' stock
     * are logged instead of guessed, because the services own those rows.
     */
    private function logChanges(array $input, array $touched, int $movementMark, int $revision, array $side = []): void
    {
        // The table arrives with `migrate`, after the new code is up.
        if (! Schema::hasTable('workspace_changes')) {
            return;
        }
        $sales = FrontendWorkspace::key('sales');
        $saleReturns = FrontendWorkspace::key('saleReturns');
        $rewardLedger = FrontendWorkspace::key('rewardLedger');
        $catalog = 'choronai-next-catalog-v1';
        $rowPatch = ! isset($input['changes']);

        $whole = [];
        $rows = [];
        // An older tab (or the first import) still sends whole collections.
        foreach ($input['changes'] ?? [] as $key => $_) {
            $whole[$key] = true;
        }
        foreach ($input['ops'] ?? [] as $key => $ops) {
            if (! array_key_exists('rows', $ops)) {
                $whole[$key] = true; // settings, permissions, logo: one value

                continue;
            }
            foreach ($ops['rows']['upsert'] ?? [] as $row) {
                if (isset($row['id'])) {
                    $rows[$key][(string) $row['id']] = 'upsert';
                }
            }
            foreach ($ops['rows']['remove'] ?? [] as $id) {
                $rows[$key][(string) $id] = 'remove';
            }
        }
        // Rows named by the services and rows whose labels point at an edited
        // master row are logged by id for both patch styles.
        foreach ($side as $key => $ops) {
            if (isset($whole[$key])) {
                continue;
            }
            foreach ($ops['upsert'] ?? [] as $id) {
                $rows[$key][(string) $id] = 'upsert';
            }
            foreach ($ops['remove'] ?? [] as $id) {
                $rows[$key][(string) $id] = 'remove';
            }
        }
        if (! $rowPatch) {
            if (in_array($sales, $touched, true)) {
                // A sale also moves points, the reward ledger and linked returns.
                foreach ([FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers'),
                    $saleReturns, $rewardLedger] as $key) {
                    $whole[$key] = true;
                }
            } elseif (in_array($saleReturns, $touched, true) || in_array($rewardLedger, $touched, true)) {
                // A return reverses points; a redeem spends them.
                foreach ([FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers'),
                    $rewardLedger] as $key) {
                    $whole[$key] = true;
                }
            }
            // A branch names its warehouse: that warehouse row changes too.
            if (in_array(FrontendWorkspace::key('branches'), $touched, true)) {
                $whole[FrontendWorkspace::key('warehouses')] = true;
            }
            // A new price appends to the price history.
            if (in_array($catalog, $touched, true)) {
                $whole['choronai-next-price-history-v1'] = true;
            }
            // Stock documents and sales move stock: name the products so no tab
            // keeps a stale quantity in stock_by_location.
            foreach ([$sales, $saleReturns, FrontendWorkspace::key('stockReceives'),
                FrontendWorkspace::key('stockIssues'), FrontendWorkspace::key('adjustments')] as $mover) {
                if (in_array($mover, $touched, true)) {
                    foreach (DB::table('stock_movements')->where('id', '>', $movementMark)
                        ->distinct()->pluck('product_id') as $productId) {
                        $rows[$catalog][(string) $productId] = 'upsert';
                    }

                    break;
                }
            }
        }

        // Receiving branch accepts a transfer by changing the issue only; the
        // receipt itself is created on the server with an id no browser sent,
        // so name it here or other tabs would never see it.
        $issues = FrontendWorkspace::key('stockIssues');
        if (in_array($issues, $touched, true)) {
            $issueIds = [];
            foreach ($input['ops'][$issues]['rows']['upsert'] ?? [] as $row) {
                if (isset($row['id'])) {
                    $issueIds[] = (string) $row['id'];
                }
            }
            if ($issueIds) {
                foreach (DB::table('stock_documents')->where('kind', 'receive')
                    ->where(fn ($query) => $query->whereIn('transfer_id', $issueIds)->orWhereIn('short_of', $issueIds))
                    ->pluck('id') as $receiptId) {
                    $rows[FrontendWorkspace::key('stockReceives')][(string) $receiptId] = 'upsert';
                }
            } elseif (! empty($input['changes'][$issues])) {
                $whole[FrontendWorkspace::key('stockReceives')] = true;
            }
        }

        $now = now();
        $entries = [];
        foreach ($whole as $key => $_) {
            $entries[] = ['revision' => $revision, 'collection' => $key, 'row_id' => null,
                'op' => 'full', 'created_at' => $now];
        }
        foreach ($rows as $key => $byId) {
            if (isset($whole[$key])) {
                continue;
            }
            foreach ($byId as $id => $op) {
                $entries[] = ['revision' => $revision, 'collection' => $key, 'row_id' => $id,
                    'op' => $op, 'created_at' => $now];
            }
        }
        foreach (array_chunk($entries, 500) as $chunk) {
            DB::table('workspace_changes')->insert($chunk);
        }
    }

    /**
     * The rows this commit wrote, keyed by collection, plus the ids that no
     * longer exist; the browser merges them by id and keeps every other row.
     */
    private function patched(Request $request, FrontendWorkspace $workspace, array $touched, array $idsByKey, array $side = []): array
    {
        $affected = array_intersect_key($idsByKey, array_flip($touched));
        foreach ($side as $key => $ops) {
            $ids = array_map('strval', [
                ...($affected[$key] ?? []), ...($ops['upsert'] ?? []), ...($ops['remove'] ?? []),
            ]);
            $ids = array_values(array_unique($ids));
            if ($ids) {
                $affected[$key] = $ids;
            }
        }
        $snapshot = $affected ? $workspace->snapshot($request, array_keys($affected), $affected)['data'] : [];
        $found = [];
        foreach ($affected as $key => $_) {
            $found[$key] = array_map(fn ($row) => (string) $row['id'], $snapshot[$key] ?? []);
        }
        $removed = [];
        $touchedIds = array_intersect_key($idsByKey, array_flip($touched));
        foreach ($touchedIds as $key => $ids) {
            $removed[$key] = array_values(array_diff(array_map('strval', $ids), $found[$key] ?? []));
        }
        foreach ($side as $key => $ops) {
            $gone = array_values(array_diff(array_map('strval', $ops['remove'] ?? []), $found[$key] ?? []));
            if ($gone) {
                $removed[$key] = array_values(array_unique([...($removed[$key] ?? []), ...$gone]));
            }
        }
        // Settings patches and fields-only collections come back whole; row
        // patches and the side rows they moved come back by id.
        $full = [];
        $whole = array_values(array_diff($touched, array_keys($affected)));
        if ($whole) {
            $full = $workspace->snapshot($request, $whole)['data'];
        }

        return ['initialized' => true, 'backend' => 'laravel',
            'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'),
            'patch' => true, 'data' => $snapshot, 'removed' => $removed, 'full' => $full];
    }

    /**
     * The cards, customers, ledger entries, returns and sales a commit's
     * commands can touch, read before and after so the change log names only
     * those rows instead of replacing whole history collections.
     */
    private function sideEffectState(array $idsByKey, array $extraSaleIds = []): array
    {
        $saleIds = array_values(array_unique([
            ...array_map('strval', $idsByKey[FrontendWorkspace::key('sales')] ?? []),
            ...array_map('strval', $extraSaleIds),
        ]));
        $returnIds = array_values(array_unique(array_map('strval', $idsByKey[FrontendWorkspace::key('saleReturns')] ?? [])));
        $ledgerIds = array_values(array_unique(array_map('strval', $idsByKey[FrontendWorkspace::key('rewardLedger')] ?? [])));
        $returns = collect();
        if ($saleIds || $returnIds) {
            $query = DB::table('sale_returns')->select('id', 'sale_id');
            $query->where(function ($where) use ($saleIds, $returnIds) {
                if ($returnIds) {
                    $where->whereIn('id', $returnIds);
                    if ($saleIds) {
                        $where->orWhereIn('sale_id', $saleIds);
                    }
                } elseif ($saleIds) {
                    $where->whereIn('sale_id', $saleIds);
                }
            });
            $returns = $query->get();
        }
        $allSales = array_values(array_unique([
            ...$saleIds,
            ...$returns->pluck('sale_id')->filter()->map(fn ($id) => (string) $id)->all(),
        ]));
        $sales = $allSales
            ? DB::table('sales')->whereIn('id', $allSales)->select('id', 'member_card_id', 'customer_id', 'deleted_at')->get()
            : collect();
        $entries = collect();
        if ($allSales || $ledgerIds) {
            $query = DB::table('reward_entries')->select('id', 'sale_id', 'member_card_id', 'customer_id');
            $query->where(function ($where) use ($allSales, $ledgerIds) {
                if ($ledgerIds) {
                    $where->whereIn('id', $ledgerIds);
                    if ($allSales) {
                        $where->orWhereIn('sale_id', $allSales);
                    }
                } elseif ($allSales) {
                    $where->whereIn('sale_id', $allSales);
                }
            });
            $entries = $query->get();
        }
        $ids = fn (array $values): array => array_values(array_unique(array_filter(
            array_map(fn ($value) => $value === null ? '' : (string) $value, $values),
            fn ($value) => $value !== ''
        )));

        return [
            FrontendWorkspace::key('sales') => $ids($sales->whereNull('deleted_at')->pluck('id')->all()),
            FrontendWorkspace::key('memberCards') => $ids([...$sales->pluck('member_card_id')->all(), ...$entries->pluck('member_card_id')->all()]),
            FrontendWorkspace::key('customers') => $ids([...$sales->pluck('customer_id')->all(), ...$entries->pluck('customer_id')->all()]),
            FrontendWorkspace::key('rewardLedger') => $ids($entries->pluck('id')->all()),
            FrontendWorkspace::key('saleReturns') => $ids($returns->pluck('id')->all()),
        ];
    }

    /** Compares before/after side states and splits ids into stored and gone. */
    private function sideEffectChanges(array $before, array $after): array
    {
        $tables = [
            FrontendWorkspace::key('sales') => ['sales', true],
            FrontendWorkspace::key('memberCards') => ['member_cards', false],
            FrontendWorkspace::key('customers') => ['customers', false],
            FrontendWorkspace::key('rewardLedger') => ['reward_entries', false],
            FrontendWorkspace::key('saleReturns') => ['sale_returns', true],
        ];
        $out = [];
        foreach ($tables as $key => [$table, $soft]) {
            $ids = array_values(array_unique([
                ...array_map('strval', $before[$key] ?? []),
                ...array_map('strval', $after[$key] ?? []),
            ]));
            if (! $ids) {
                continue;
            }
            $query = DB::table($table)->whereIn('id', $ids);
            if ($soft) {
                $query->whereNull('deleted_at');
            }
            $stored = $query->pluck('id')->map(fn ($id) => (string) $id)->all();
            $out[$key] = [
                'upsert' => array_values(array_intersect($ids, $stored)),
                'remove' => array_values(array_diff($ids, $stored)),
            ];
        }

        return $out;
    }

    /** Products whose stock movements this commit removes or rewrites. */
    private function stockProductsFor(array $idsByKey, array $saleIds): array
    {
        $pairs = [];
        if ($saleIds) {
            $pairs[] = ['sale', $saleIds];
            $returnIds = DB::table('sale_returns')->whereIn('sale_id', $saleIds)
                ->pluck('id')->map(fn ($id) => (string) $id)->all();
            if ($returnIds) {
                $pairs[] = ['sale_return', $returnIds];
            }
        }
        foreach ([FrontendWorkspace::key('stockReceives'), FrontendWorkspace::key('stockIssues'),
            FrontendWorkspace::key('adjustments')] as $key) {
            if (! empty($idsByKey[$key])) {
                $pairs[] = ['stock_document', array_map('strval', $idsByKey[$key])];
            }
        }
        if (! $pairs) {
            return [];
        }
        $query = DB::table('stock_movements');
        $query->where(function ($where) use ($pairs) {
            foreach ($pairs as [$type, $ids]) {
                $where->orWhere(function ($inner) use ($type, $ids) {
                    $inner->where('document_type', $type)->whereIn('document_id', $ids);
                });
            }
        });

        return $query->distinct()->pluck('product_id')->map(fn ($id) => (string) $id)->all();
    }

    /** Price-history row ids for the named products. */
    private function priceChangeIds(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('strval', $productIds)));
        if (! $productIds) {
            return [];
        }

        return DB::table('price_changes')->whereIn('product_id', $productIds)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Rebuilds one collection from the browser's patch (src/lib/sync.ts diff):
     * a save then sends only the rows it changed, not the whole history.
     */
    private function replay(mixed $current, array $ops): mixed
    {
        if (array_key_exists('rows', $ops)) {
            $remove = array_map('strval', $ops['rows']['remove'] ?? []);
            $rows = collect(is_array($current) ? $current : [])
                ->reject(fn ($row) => in_array((string) ($row['id'] ?? ''), $remove, true))
                ->values();
            foreach ($ops['rows']['upsert'] ?? [] as $row) {
                $at = $rows->search(fn ($item) => (string) ($item['id'] ?? '') === (string) ($row['id'] ?? ''));
                if ($at === false) {
                    $rows->push($row);
                } else {
                    $rows->put($at, $row);
                }
            }

            return $rows->all();
        }
        if (array_key_exists('fields', $ops)) {
            $merged = is_array($current) ? $current : [];
            foreach ($ops['fields'] ?? [] as $field => $value) {
                $merged[$field] = $value;
            }
            foreach ($ops['removed'] ?? [] as $field) {
                unset($merged[$field]);
            }

            return $merged;
        }
        abort_unless(array_key_exists('value', $ops), 422, 'Invalid workspace patch.');

        return $ops['value'];
    }

    /** A branch names its warehouse: point that warehouse at the branch. */
    private function linkBranches(array $changes): array
    {
        $linked = ['warehouses' => [], 'branches' => []];
        foreach ($changes[FrontendWorkspace::key('branches')] ?? [] as $branch) {
            // Only shop branches (kind "branch") own a warehouse.
            if (($branch['kind'] ?? 'branch') !== 'branch') {
                continue;
            }
            $branchId = (string) ($branch['id'] ?? '');
            if ($branchId === '' || ! Models\Branch::whereKey($branchId)->exists()) {
                continue;
            }
            $warehouse = Models\Warehouse::where('name', $branch['warehouse'] ?? '')->first();
            if (! $warehouse) {
                continue;
            }
            // One shop branch owns one warehouse: detach any warehouse that
            // still points here so old stock does not leak into the branch.
            $stale = Models\Warehouse::where('branch_id', $branchId)
                ->where('id', '!=', $warehouse->id)->get();
            foreach ($stale as $other) {
                $other->update(['branch_id' => null]);
                $linked['warehouses'][] = (string) $other->id;
                $linked['branches'][] = $branchId;
            }
            if ($warehouse->branch_id !== $branchId) {
                $oldBranchId = $warehouse->branch_id;
                $warehouse->update(['branch_id' => $branchId, 'type' => 'branch']);
                $linked['warehouses'][] = (string) $warehouse->id;
                $linked['branches'][] = $branchId;
                if ($oldBranchId !== null) {
                    $linked['branches'][] = (string) $oldBranchId;
                }
            }
        }

        return [
            'warehouses' => array_values(array_unique($linked['warehouses'])),
            'branches' => array_values(array_unique($linked['branches'])),
        ];
    }

    /**
     * Rows whose displayed labels come from master data another row points at.
     * Renaming a warehouse, branch, customer, user or group would otherwise
     * leave cached snapshots and open tabs showing the old label.
     *
     * @return array<string, array<int, string>> collection key => row ids
     */
    private function masterDependents(array $before, array $changes, array $linked): array
    {
        $master = [
            'warehouses' => ['name', 'branch', 'branch_id'],
            'branches' => ['name', 'warehouse'],
            'customers' => ['name', 'phone'],
            'users' => ['username'],
            'userGroups' => ['name', 'description'],
        ];
        $changed = ['warehouses' => [], 'branches' => [], 'customers' => [], 'users' => [], 'userGroups' => []];
        $renamedBranches = [];
        foreach ($master as $name => $fields) {
            $key = FrontendWorkspace::key($name);
            foreach ($this->delta($before, $changes, $key) as [$old, $new]) {
                $id = (string) ($new['id'] ?? $old['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                if ($this->labelChanged($old, $new, $fields)) {
                    $changed[$name][$id] = true;
                }
                if ($name === 'branches' && $this->labelChanged($old, $new, ['name'])) {
                    $renamedBranches[$id] = true;
                }
            }
        }
        foreach ($linked['warehouses'] as $id) {
            $changed['warehouses'][(string) $id] = true;
        }
        foreach ($linked['branches'] as $id) {
            $changed['branches'][(string) $id] = true;
        }
        $warehouseIds = array_map('strval', array_keys($changed['warehouses']));
        $branchIds = array_map('strval', array_keys($changed['branches']));
        $customerIds = array_map('strval', array_keys($changed['customers']));
        $userIds = array_map('strval', array_keys($changed['users']));
        $groupIds = array_map('strval', array_keys($changed['userGroups']));
        if (! $warehouseIds && ! $branchIds && ! $customerIds && ! $userIds && ! $groupIds) {
            return [];
        }
        $out = [];
        $add = function (string $key, iterable $ids) use (&$out) {
            foreach ($ids as $id) {
                if ($id !== null && $id !== '') {
                    $out[$key][(string) $id] = true;
                }
            }
        };

        $branchOut = array_flip($branchIds);
        $warehouseOut = array_flip($warehouseIds);
        // The branch that used to own an edited warehouse (found in the
        // before-snapshot) also loses its derived warehouse label.
        foreach ($before[FrontendWorkspace::key('warehouses')] ?? [] as $row) {
            if (is_array($row) && isset($row['id'], $row['branch_id'])
                && in_array((string) $row['id'], $warehouseIds, true)) {
                $branchOut[(string) $row['branch_id']] = true;
            }
        }
        if ($warehouseIds) {
            foreach (Models\Warehouse::whereIn('id', $warehouseIds)->get(['id', 'branch_id']) as $row) {
                if ($row->branch_id !== null) {
                    $branchOut[(string) $row->branch_id] = true;
                }
            }
        }
        // A branch rename changes the branch label shown on its warehouses and
        // documents (unlinked warehouses fall back to the first branch name).
        $branchWarehouses = [];
        if ($renamedBranches) {
            $branchWarehouses = Models\Warehouse::whereIn('branch_id', array_keys($renamedBranches))
                ->orWhereNull('branch_id')->pluck('id')->map(fn ($id) => (string) $id)->all();
            foreach ($branchWarehouses as $id) {
                $warehouseOut[$id] = true;
            }
        }
        $add(FrontendWorkspace::key('warehouses'), array_keys($warehouseOut));
        $add(FrontendWorkspace::key('branches'), array_keys($branchOut));

        $docWarehouseIds = array_values(array_unique([...$warehouseIds, ...$branchWarehouses]));
        if ($docWarehouseIds || $customerIds || $userIds) {
            $salesScope = function ($query) use ($docWarehouseIds, $customerIds, $userIds) {
                if ($docWarehouseIds) {
                    $query->orWhereIn('warehouse_id', $docWarehouseIds);
                }
                if ($customerIds) {
                    $query->orWhereIn('customer_id', $customerIds);
                }
                if ($userIds) {
                    $query->orWhereIn('created_by', $userIds);
                }
            };
            $add(FrontendWorkspace::key('sales'), DB::table('sales')->whereNull('deleted_at')->where($salesScope)->pluck('id'));
            $add(FrontendWorkspace::key('saleReturns'), DB::table('sale_returns')->whereNull('deleted_at')->where($salesScope)->pluck('id'));
        }
        if ($docWarehouseIds || $userIds) {
            foreach (['stockReceives' => 'receive', 'stockIssues' => 'issue', 'adjustments' => 'adjustment'] as $name => $kind) {
                $add(FrontendWorkspace::key($name), DB::table('stock_documents')->whereNull('deleted_at')
                    ->where('kind', $kind)
                    ->where(function ($query) use ($docWarehouseIds, $userIds) {
                        if ($docWarehouseIds) {
                            $query->orWhereIn('warehouse_id', $docWarehouseIds)
                                ->orWhereIn('to_warehouse_id', $docWarehouseIds);
                        }
                        if ($userIds) {
                            $query->orWhereIn('created_by', $userIds);
                        }
                    })->pluck('id'));
            }
        }
        if ($warehouseIds || $userIds) {
            $add(FrontendWorkspace::key('registers'), DB::table('registers')
                ->where(function ($query) use ($warehouseIds, $userIds) {
                    if ($warehouseIds) {
                        $query->orWhereIn('warehouse_id', $warehouseIds);
                    }
                    if ($userIds) {
                        $query->orWhereIn('user_id', $userIds);
                    }
                })->pluck('id'));
        }
        if ($warehouseIds || $customerIds) {
            $add(FrontendWorkspace::key('suspendedSales'), DB::table('suspended_sales')
                ->where(function ($query) use ($warehouseIds, $customerIds) {
                    if ($warehouseIds) {
                        $query->orWhereIn('warehouse_id', $warehouseIds);
                    }
                    if ($customerIds) {
                        $query->orWhereIn('customer_id', $customerIds);
                    }
                })->pluck('id'));
        }
        if ($customerIds) {
            $add(FrontendWorkspace::key('memberCards'), DB::table('member_cards')
                ->whereIn('customer_id', $customerIds)->pluck('id'));
        }
        if ($userIds) {
            $add(FrontendWorkspace::key('rewardLedger'), DB::table('reward_entries')
                ->whereIn('created_by', $userIds)->pluck('id'));
        }
        if ($groupIds) {
            $add(FrontendWorkspace::key('users'), DB::table('users')->whereIn('group_id', $groupIds)
                ->where('username', 'not like', '%#deleted#%')->pluck('id'));
        }
        if ($warehouseIds) {
            // stock_by_location keys start with the warehouse's branch id.
            $add('choronai-next-catalog-v1', DB::table('stock_levels')
                ->whereIn('warehouse_id', $warehouseIds)->distinct()->pluck('product_id'));
        }

        $dependents = [];
        foreach ($out as $key => $ids) {
            $dependents[$key] = array_map('strval', array_keys($ids));
        }

        return $dependents;
    }

    private function labelChanged(?array $old, ?array $new, array $fields): bool
    {
        if (! $old || ! $new) {
            return true;
        }
        foreach ($fields as $field) {
            if (array_key_exists($field, $new) && ! $this->equal($old[$field] ?? null, $new[$field])) {
                return true;
            }
        }

        return false;
    }

    private function delta(array $before, array $changes, string $key): array
    {
        if (! array_key_exists($key, $changes)) {
            return [];
        }
        $old = collect($before[$key])->keyBy('id');
        $next = collect($changes[$key])->keyBy('id');
        $out = [];
        foreach ($old->keys()->merge($next->keys())->unique() as $id) {
            if (! $this->equal($old->get($id), $next->get($id))) {
                $out[] = [$old->get($id), $next->get($id)];
            }
        }

        return $out;
    }

    private function rows(Request $request, array $before, array $changes, string $key, string $path, array $fields): void
    {
        if ($path === 'area-catalogs') {
            foreach ($this->delta($before, $changes, $key) as [$old, $row]) {
                if ($old && $row && $this->same($old, $row, $fields)) {
                    continue;
                }
                abort(405, 'Area catalogs are saved through the catalog area endpoint.');
            }

            return;
        }
        foreach ($this->delta($before, $changes, $key) as [$old, $row]) {
            if (! $row) {
                $this->call($request, 'DELETE', $path.'/'.$old['id']);

                continue;
            }
            $normalized = $row;
            if ($path === 'warehouses') {
                $normalized['branch_id'] = Models\Branch::where('name', $row['branch'] ?? '')->value('id');
                $normalized['type'] = $row['type'] ?? 'branch';
            }
            if ($path === 'users') {
                $normalized['group_id'] = $row['group_id'] ?? Models\UserGroup::where('description', $row['group'] ?? '')->orWhere('name', $row['group'] ?? '')->value('id');
            }
            if ($path === 'suspended-sales') {
                $normalized['warehouse_id'] = $this->warehouse($row);
                $normalized['customer_id'] = Models\Customer::where('name', $row['customer'] ?? '')->value('id');
            }
            if ($old && $this->same($old, $normalized, $fields)) {
                continue;
            }
            $body = collect($normalized)->only($fields)->all();
            if (! $old) {
                $body['id'] = $row['id'];
            }
            $this->call($request, $old ? 'PATCH' : 'POST', $path.($old ? '/'.$row['id'] : ''), $body);
        }
    }

    private function same(array $old, array $new, array $fields): bool
    {
        foreach ($fields as $field) {
            if (! $this->equal($old[$field] ?? null, $new[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compares a stored value with what the browser sent back. Requests turn
     * "" into null and JSON turns 2.000 into 2, so both sides are normalised.
     */
    private function equal(mixed $a, mixed $b): bool
    {
        // Stored rows can hold models/collections: compare their JSON form.
        $plain = fn ($value) => json_decode(json_encode($value), true);

        return json_encode(self::normalize($plain($a))) === json_encode(self::normalize($plain($b)));
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = array_map(self::normalize(...), $value);
            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }
        if ($value === '') {
            return null;
        }
        if (is_numeric($value) && ! is_string($value)) {
            return (float) $value;
        }
        // Leading-zero strings (phone numbers, PLU/SKU codes) are text, not
        // numbers: "00123" and "123" are different values. Only canonical
        // numeric strings (and safe lengths) compare as numbers.
        if (is_string($value) && preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $value)) {
            $integer = strstr(ltrim($value, '-'), '.', true);
            $integer = $integer === false ? ltrim($value, '-') : $integer;
            if (strlen($integer) <= 15) {
                return (float) $value;
            }
        }

        return $value;
    }

    private function warehouse(array $row): ?string
    {
        return $row['warehouse_id'] ?? Models\Warehouse::where('name', $row['warehouse'] ?? '')->value('id');
    }

    private function call(Request $parent, string $method, string $path, array $body = []): void
    {
        $request = Request::create('/api/v1/'.$path, $method, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => $parent->header('Authorization'),
        ], json_encode($body));
        $request->attributes->set('workspace_internal', true);
        $request->setUserResolver($parent->getUserResolver());
        $originalRoute = Route::getCurrentRoute();
        try {
            app()->instance('request', $request);
            $response = Route::dispatch($request);
            if ($response->getStatusCode() >= 400) {
                throw new HttpResponseException($response);
            }
        } finally {
            app()->instance('request', $parent);
            if ($originalRoute) {
                $parent->setRouteResolver(fn () => $originalRoute);
            }
        }
    }
}
