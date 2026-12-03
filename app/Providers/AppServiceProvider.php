<?php

namespace App\Providers;

use App\Support\RequestInfo;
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
                    ...RequestInfo::lines($request),
                    'គណនី: '.($account !== '' ? $account : '—'),
                    'ប្រភេទ: សាកចូលដោយស្វ័យប្រវត្តិ (brute force)',
                    'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
                    'IP នេះត្រូវបានហាមបណ្តោះអាសន្ន ១ នាទី។',
                ]));

                return response()->json(
                    ['message' => 'Too many sign-in attempts. Try again in a minute.'],
                    429,
                    $headers,
                );
            }));

        // 240 calls a minute per signed-in device: far above a busy cashier,
        // low enough that a script cannot pull the whole shop quickly. Keyed
        // by the token because customer tokens resolve to a Customer model,
        // which has no auth identifier to throttle by.
        RateLimiter::for('api-user', function (Request $request) {
            $token = $request->bearerToken();
            $user = $request->user();
            $key = $token
                ? hash('sha256', $token)
                : ($user && method_exists($user, 'getAuthIdentifier')
                    ? (string) $user->getAuthIdentifier()
                    : (string) $request->ip());

            return Limit::perMinute(240)->by($key)->response(function (Request $request, array $headers) use ($key) {
                $user = $request->user();
                $who = $user
                    ? (string) ($user->username ?? $user->phone ?? $user->name ?? '#'.$user->getKey())
                    : '—';
                Telegram::alertOnce('api-user:'.substr(hash('sha256', $key), 0, 24), implode("\n", [
                    '🚨 Choronai: ការហៅ API លើសកំណត់ (240 ដង/នាទី)',
                    ...RequestInfo::lines($request),
                    'គណនី: '.$who,
                    'ប្រភេទ: script ទាញទិន្នន័យ ឬឧបករណ៍ខុស',
                    'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
                ]));

                return response()->json(
                    ['message' => 'Too many requests. Try again in a minute.'],
                    429,
                    $headers,
                );
            });
        });
    }
}
