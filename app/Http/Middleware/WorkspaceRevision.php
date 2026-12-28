<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** All API writers share a revision lock so browser snapshots detect external changes. */
class WorkspaceRevision
{
    public function handle(Request $request, Closure $next)
    {
        // Until `php artisan migrate` has created the tables, do nothing. Not
        // cached: the deploy starts the new code before it migrates, and the
        // workers must begin bumping as soon as the tables exist.
        if ($request->isMethod('GET') || $request->isMethod('HEAD') || $request->is('api/v1/auth/*')
            || $request->is('api/v1/mobile/*')
            || $request->is('api/v1/frontend/workspace') || $request->attributes->get('workspace_internal')
            // Pure side writes (device heartbeats, PIN checks, file uploads,
            // password resets) do not change any workspace collection, so they
            // must not force every tab to reload a full snapshot.
            || $request->is('api/v1/scale/*')
            // Mobile App settings are no longer a workspace collection.
            || $request->is('api/v1/settings/mobile')
            || $request->is('api/v1/pos/verify-pin')
            || $request->is('api/v1/pos/devices')
            // Online Orders are polled by the branch screen, not a workspace
            // collection. Confirm Payment creates a real Sale, so that one
            // still bumps the revision for the tabs that show sales/stock.
            || ($request->is('api/v1/online-orders', 'api/v1/online-orders/*')
                && ! $request->is('api/v1/online-orders/*/confirm-payment'))
            || $request->is('api/v1/uploads/images', 'api/v1/uploads/images/*')
            || $request->is('api/v1/users/*/password')
            || ! Schema::hasTable('workspace_revisions')) {
            return $next($request);
        }

        return DB::transaction(function () use ($request, $next) {
            DB::table('workspace_revisions')->where('id', 1)->lockForUpdate()->first();
            $response = $next($request);
            if ($response->getStatusCode() < 400) {
                DB::table('workspace_revisions')->where('id', 1)->increment('revision');
                // This write skipped the workspace commit, so the change log
                // cannot describe it: make delta readers start from a snapshot.
                if (Schema::hasTable('workspace_changes')) {
                    DB::table('workspace_changes')->insert([
                        'revision' => (int) DB::table('workspace_revisions')->where('id', 1)->value('revision'),
                        'collection' => '*', 'row_id' => null, 'op' => 'reset', 'created_at' => now(),
                    ]);
                }
            }

            return $response;
        });
    }
}
