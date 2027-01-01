<?php

namespace App\Http\Middleware;

use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Settings → System Settings → Online Orders turns the whole module off. */
class OnlineOrdersEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Settings::onlineOrdersEnabled(), 403, 'Online Orders is turned off in Settings.');

        return $next($request);
    }
}
