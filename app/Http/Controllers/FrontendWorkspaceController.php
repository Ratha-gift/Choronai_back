<?php

namespace App\Http\Controllers;

use App\Models;
use App\Services\FrontendWorkspace;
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
    public function show(Request $request, FrontendWorkspace $workspace)
    {
        // A retry after a conflict only needs the current revision; fetching
        // every collection to learn one number made each 409 expensive.
        if ($request->boolean('meta')) {
            return ['initialized' => true, 'backend' => 'laravel',
                'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision')];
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
        return $this->cached($request, $workspace);
    }

    /**
     * Full snapshots are rebuilt from every collection, so keep one per user
     * for a minute and catch it up from the change log on later reads: the
     * answer still carries the current revision, like a fresh build would.
     * The key never uses the role alone — the snapshot carries the user's own
     * rows (own users row, own registers, own-sales filter, suspended sales).
     */
    private function cached(Request $request, FrontendWorkspace $workspace): array
    {
        $user = $request->user();
        $key = 'workspace-snapshot:'.$user->id.':'.$this->scope($user);
        $cached = Cache::get($key);
        if ($cached === null) {
            $lock = Cache::lock($key.'.lock', 30);
            try {
                $cached = $lock->block(10, function () use ($key, $request, $workspace) {
                    $cached = Cache::get($key);
                    if ($cached === null) {
                        $cached = $this->build($request, $workspace);
                        Cache::put($key, $cached, 60);
                    }

                    return $cached;
                });
            } catch (LockTimeoutException) {
                // A slow build must never turn a login into an error: build
                // beside the lock holder and share the result after this.
                $cached = $this->build($request, $workspace);
                Cache::put($key, $cached, 60);

                return $cached;
            }
        }

        $revision = (int) DB::table('workspace_revisions')->where('id', 1)->value('revision');
        if ($revision === $cached['revision']) {
            return $cached;
        }
        $cached = $this->merge($cached, $this->changes($request, $workspace, $cached['revision']));
        Cache::put($key, $cached, 60);

        return $cached;
    }

    private function build(Request $request, FrontendWorkspace $workspace): array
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

    /** Everything besides the data itself that shapes one user's snapshot. */
    private function scope(Models\User $user): string
    {
        return sha1(json_encode([
            $user->id, $user->username, $user->group_id, $user->branch,
            (bool) $user->group?->is_owner,
            collect($user->group?->permissions ?? [])->sort()->values()->all(),
        ]));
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
            $reset = fn () => ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision,
                'reset' => true, 'data' => $workspace->snapshot($request)['data']];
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
            foreach ($log as $row) {
                // A direct API write (POS, mobile) bumps the revision without
                // describing itself: start over instead of guessing.
                if ($row->op === 'reset' || $row->collection === '*') {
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
            // `full` is rebuilt for this reader, so what they may not see never
            // leaves the server; a removed ID the reader could not see is
            // harmless (the browser has no row to drop).
            $full = $whole ? $workspace->snapshot($request, array_keys($whole))['data'] : [];
            $patched = [];
            foreach ($ids as $key => $byId) {
                if (isset($whole[$key])) {
                    continue;
                }
                $rows = $workspace->snapshot($request, [$key], [$key => array_keys($byId)])['data'][$key] ?? [];
                if ($rows) {
                    $patched[$key] = $rows;
                }
            }
            foreach ($removed as $key => $byId) {
                $removed[$key] = array_keys($byId);
            }

            return ['initialized' => true, 'backend' => 'laravel', 'revision' => $revision, 'delta' => true,
                'since' => $since, 'data' => $patched, 'removed' => $removed, 'full' => $full];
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

        return DB::transaction(function () use ($request, $workspace, $input) {
            $revision = DB::table('workspace_revisions')->where('id', 1)->lockForUpdate()->value('revision');
            $hash = hash('sha256', json_encode($input));
            if ($prior = DB::table('workspace_commits')->where('id', $input['id'])->first()) {
                abort_unless($prior->user_id === $request->user()->id && hash_equals($prior->payload_hash, $hash), 409, 'Commit ID has already been used.');

                return $workspace->snapshot($request);
            }
            abort_unless((int) $revision === $input['revision'], 409, 'Another device changed the data. Reload and reconcile pending work.');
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
            // Referenced lists are saved before business commands. Derived balances are
            // never accepted: the stock, sale and reward services calculate those.
            foreach (Resources::all() as $path => [, , , $rules]) {
                $name = Str::camel(str_replace('-', '_', $path));
                $this->rows($request, $before, $changes, FrontendWorkspace::key($name), $path, array_keys($rules));
            }
            // after branches and warehouses are saved; only for users who may edit them
            if ($request->user()->hasPermission('settings.edit')) {
                $this->linkBranches($changes);
            }
            $this->rows($request, $before, $changes, FrontendWorkspace::key('userGroups'), 'user-groups', ['name', 'description']);
            // Users sync without their password: it is set through
            // PUT users/{user}/password and never enters a collection.
            $this->rows($request, $before, $changes, FrontendWorkspace::key('users'), 'users', ['first_name', 'last_name', 'username', 'email', 'phone', 'gender', 'branch', 'group_id', 'status']);
            $productFields = ['sku', 'name', 'type', 'category', 'sub_category', 'brand', 'unit', 'sale_unit', 'purchase_unit', 'price', 'cost', 'additional', 'alert_quantity', 'promotion', 'image', 'gallery', 'custom_fields', 'details', 'invoice_details', 'combo_items', 'suppliers', 'prices'];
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
            foreach (['system', 'pos', 'mobile'] as $scope) {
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
            DB::table('workspace_revisions')->where('id', 1)->increment('revision');
            DB::table('workspace_commits')->insert(['id' => $input['id'], 'user_id' => $request->user()->id,
                'payload_hash' => $hash, 'revision' => $revision + 1, 'created_at' => now()]);
            // Same transaction as the revision bump: a reader that sees the new
            // revision always sees its log, and a duplicate commit returned
            // above never logs twice.
            $this->logChanges($input, $touched, $movementMark, $revision + 1);

            // Send back only what this commit can have changed; the browser
            // merges those collections and keeps the rest. Other deletes still
            // get every collection, because the service can undo rows in
            // collections the browser did not send.
            $removes = collect($input['ops'] ?? [])->contains(fn ($ops) => ! empty($ops['rows']['remove']));
            $salesKey = FrontendWorkspace::key('sales');
            // A deleted sale is answered like a saved one: the rows it removed,
            // what a sale moves (points, ledger, returns) and the menu's stock
            // rows. Deleting one sale rewrote the shop's whole history for the
            // deleting tab (~10 s on 5,800 sales).
            $saleDelete = $removes && in_array($salesKey, $touched, true);
            // A browser that merges rows by id gets just the rows it wrote.
            if (($input['patch'] ?? false) && ! isset($input['changes']) && (! $removes || $saleDelete) && $touched) {
                return $this->patched($request, $workspace, $touched, $idsByKey);
            }
            $changed = ! empty($input['partial']) && ! isset($input['changes']) && (! $removes || $saleDelete) && $touched
                ? $touched : null;
            if ($changed) {
                // A sale also moves points, the reward ledger and linked returns.
                if (in_array($salesKey, $changed, true)) {
                    $changed = [...$changed, FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers'),
                        FrontendWorkspace::key('rewardLedger'), FrontendWorkspace::key('saleReturns')];
                }
            }
            $snapshot = $workspace->snapshot($request, $changed);
            if ($changed) {
                $snapshot['partial'] = true;
            }

            return $snapshot;
        });
    }

    /**
     * Writes the commit's changes to workspace_changes so other tabs can fetch
     * only them. Rows come from the browser's ops; what a sale moves (points,
     * balances, ledger, returns), branch links and the affected products' stock
     * are logged instead of guessed, because the services own those rows.
     */
    private function logChanges(array $input, array $touched, int $movementMark, int $revision): void
    {
        // The table arrives with `migrate`, after the new code is up.
        if (! Schema::hasTable('workspace_changes')) {
            return;
        }
        $sales = FrontendWorkspace::key('sales');
        $saleReturns = FrontendWorkspace::key('saleReturns');
        $rewardLedger = FrontendWorkspace::key('rewardLedger');
        $catalog = 'choronai-next-catalog-v1';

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
    private function patched(Request $request, FrontendWorkspace $workspace, array $touched, array $idsByKey): array
    {
        $affected = array_intersect_key($idsByKey, array_flip($touched));
        $snapshot = $workspace->snapshot($request, array_keys($affected), $affected)['data'];
        $removed = [];
        foreach ($affected as $key => $ids) {
            $found = array_map(fn ($row) => (string) $row['id'], $snapshot[$key] ?? []);
            $removed[$key] = array_values(array_diff(array_map('strval', $ids), $found));
        }
        // Settings patches and what a sale moves (points, the reward ledger,
        // linked returns) come back whole so the browser replaces those.
        $full = [];
        $whole = array_values(array_diff($touched, array_keys($affected)));
        if ($whole) {
            $full = $workspace->snapshot($request, $whole)['data'];
        }
        if (in_array(FrontendWorkspace::key('sales'), $touched, true)) {
            $full = [...$full, ...$workspace->snapshot($request, [
                FrontendWorkspace::key('memberCards'), FrontendWorkspace::key('customers'),
                FrontendWorkspace::key('rewardLedger'), FrontendWorkspace::key('saleReturns'),
            ])['data']];
        }

        return ['initialized' => true, 'backend' => 'laravel',
            'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'),
            'patch' => true, 'data' => $snapshot, 'removed' => $removed, 'full' => $full];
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
    private function linkBranches(array $changes): void
    {
        foreach ($changes[FrontendWorkspace::key('branches')] ?? [] as $branch) {
            $warehouse = Models\Warehouse::where('name', $branch['warehouse'] ?? '')->first();
            if ($warehouse && $warehouse->branch_id !== $branch['id'] && Models\Branch::whereKey($branch['id'])->exists()) {
                $warehouse->update(['branch_id' => $branch['id'], 'type' => 'branch']);
            }
        }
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
        if (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            return (float) $value;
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
