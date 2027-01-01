<?php

use App\Http\Middleware\ActiveUser;
use App\Http\Middleware\ConvertCase;
use App\Http\Middleware\DetectAbuse;
use App\Http\Middleware\OnlineOrdersEnabled;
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
        // The 173.x / 104.x … ranges are Cloudflare's edge (cloudflare.com/ips):
        // with the orange cloud on, the edge address is the peer and the real
        // client is one hop further left in X-Forwarded-For.
        $middleware->trustProxies(at: [
            '127.0.0.1', '::1',
            '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
            '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
            '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ]);
        // Scanning/injection reporting. Global because a scanner's 404 never
        // reaches a route, so route middleware would miss most of the noise.
        $middleware->append(DetectAbuse::class);
        $middleware->api(prepend: [ConvertCase::class]);
        $middleware->api(append: [WorkspaceRevision::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
        $middleware->alias([
            'perm' => RequirePermission::class,
            'active' => ActiveUser::class,
            'online-orders' => OnlineOrdersEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API always answers with JSON, also for 404 and 500.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
