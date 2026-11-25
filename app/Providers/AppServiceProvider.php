<?php

namespace App\Providers;

use App\Support\Telegram;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The controllers already stop 5 wrong tries per account per minute.
        // This caps one address trying many accounts, which that check misses.
        RateLimiter::for('login-ip', fn (Request $request) => Limit::perMinute(20)
            ->by((string) $request->ip())
            ->response(function (Request $request, array $headers) {
                $account = mb_substr((string) ($request->input('username') ?? $request->input('phone') ?? ''), 0, 60);
                Telegram::alertOnce('login-ip:'.$request->ip(), implode("\n", [
                    '🚨 Choronai: មានការសាកចូលច្រើនពេកពី IP មួយ (២០ ដង/នាទី)',
                    'IP: '.$request->ip(),
                    'គណនី: '.($account !== '' ? $account : '—'),
                    'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
                    'IP នេះត្រូវបានហាមបណ្តោះអាសន្ន ១ នាទី។',
                ]));

                return response()->json(
                    ['message' => 'Too many sign-in attempts. Try again in a minute.'],
                    429,
                    $headers,
                );
            }));
    }
}
