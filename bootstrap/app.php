<?php

use App\Http\Middleware\ActiveUser;
use App\Http\Middleware\ConvertCase;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\WorkspaceRevision;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Caddy terminates TLS and forwards the browser's scheme and address.
        // Without this Laravel thinks every request is plain http://.
        $middleware->trustProxies(at: [
            '127.0.0.1', '::1',
            '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
        ]);
        $middleware->api(prepend: [ConvertCase::class]);
        $middleware->api(append: [WorkspaceRevision::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
        $middleware->alias([
            'perm' => RequirePermission::class,
            'active' => ActiveUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API always answers with JSON, also for 404 and 500.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
