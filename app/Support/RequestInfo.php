<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Short, safe request facts for alert messages: no bodies, no passwords. */
class RequestInfo
{
    public static function lines(Request $request): array
    {
        return [
            'IP: '.($request->ip() ?: '—'),
            'ឧបករណ៍: '.self::agent($request),
            'ផ្លូវ: '.self::target($request),
        ];
    }

    public static function agent(Request $request, int $limit = 90): string
    {
        return self::clean((string) $request->userAgent(), $limit) ?: '—';
    }

    public static function target(Request $request, int $limit = 140): string
    {
        $query = $request->getQueryString();

        return self::clean($request->method().' '.$request->path().($query !== null && $query !== '' ? '?'.$query : ''), $limit);
    }

    /** Agent text without the "—" fallback, for pattern matching. */
    public static function rawAgent(Request $request): string
    {
        return self::clean((string) $request->userAgent(), 400);
    }

    public static function clean(string $value, int $limit): string
    {
        // Header values cannot contain line breaks, but query strings can.
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return Str::limit(trim($value), $limit);
    }
}
