<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Users switched to inactive lose access straight away, even with a token. */
class ActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Customer app tokens must never reach staff routes (workspace, POS ...).
        if ($user && ! $user instanceof User) {
            abort(403, 'This route needs a staff account.');
        }
        if ($user?->status === 'inactive') {
            $user->currentAccessToken()?->delete();
            abort(401, 'This account is inactive.');
        }

        return $next($request);
    }
}
