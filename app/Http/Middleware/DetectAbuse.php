<?php

namespace App\Http\Middleware;

use App\Support\RequestInfo;
use App\Support\Telegram;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Reports scanning, injection attempts and 401/403/404/429 bursts to the
 * shop's Telegram. Alert only: nothing is blocked here, and every failure is
 * swallowed so security reporting can never take the API down.
 */
class DetectAbuse
{
    /** Paths no real browser asks this app for: scanner fingerprints. */
    private const PROBES = '~(^|/)(\.env(\.bak|\.old|\.local)?|\.git|wp-admin|wp-login\.php|wp-content|xmlrpc\.php|phpmyadmin|pma|server-status|phpinfo\.php|actuator|vendor/phpunit|docker-compose\.ya?ml|\.aws|\.ssh|\.ds_store)(/|$|\.|\?)~i';

    private const TRAVERSAL = '~(\.\./|%2e%2e|%252e%252e|\.\.\\\\)~i';

    private const INJECTION = "~(union[\s/*]+select|information_schema|sleep\s*\(|benchmark\s*\(|<script|onerror\s*=|javascript:|'\s*or\s+'1'\s*=\s*'1)~i";

    private const SCANNER = '~(sqlmap|nikto|nuclei|wpscan|masscan|zgrab|dirbuster|gobuster|ffuf|hydra|acunetix|nessus|python-requests|libwww-perl|go-http-client)~i';

    /** Status → number of hits from one IP in 10 minutes before alerting. */
    private const BURSTS = [401 => 15, 403 => 15, 429 => 10, 404 => 40];

    /** At most this many abuse messages a minute, however many addresses attack. */
    private const PER_MINUTE = 12;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! Telegram::enabled()) {
            return $response;
        }

        try {
            $this->inspect($request, $response->getStatusCode());
        } catch (Throwable) {
            // Reporting is best-effort.
        }

        return $response;
    }

    private function inspect(Request $request, int $status): void
    {
        if ($request->isMethod('OPTIONS')) {
            return;
        }

        $ip = (string) ($request->ip() ?: 'unknown');
        $path = Str::limit($request->path(), 120);
        $query = Str::limit((string) $request->getQueryString(), 300);

        if ($found = $this->probe($request, $path, $query)) {
            [$type, $evidence] = $found;
            $this->notify('probe:'.$type.':'.$ip, implode("\n", [
                '🚨 Choronai: '.self::probeLabel($type),
                ...RequestInfo::lines($request),
                'ភស្តុតាង: '.Str::limit(RequestInfo::clean($evidence, 90), 90),
                'លទ្ធផល: HTTP '.$status,
                'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
            ]));

            return;
        }

        if (! isset(self::BURSTS[$status])) {
            return;
        }

        $key = 'abuse:status:'.$status.':'.$ip;
        Cache::add($key, 0, now()->addMinutes(10));
        $count = (int) Cache::increment($key);
        if ($count < self::BURSTS[$status]) {
            return;
        }

        $this->notify('burst:'.$status.':'.$ip, implode("\n", [
            '🚨 Choronai: '.self::burstLabel($status),
            ...RequestInfo::lines($request),
            'ចំនួន: '.$count.' ដង / 10 នាទី',
            'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
        ]));
    }

    /** @return array{0: string, 1: string}|null */
    private function probe(Request $request, string $path, string $query): ?array
    {
        $agent = RequestInfo::rawAgent($request);
        if ($agent !== '' && preg_match(self::SCANNER, $agent, $match)) {
            return ['tool', $match[0]];
        }

        $target = rawurldecode($path.($query !== '' ? '?'.$query : ''));
        foreach (['traversal' => self::TRAVERSAL, 'injection' => self::INJECTION] as $type => $pattern) {
            if (preg_match($pattern, $target, $match)) {
                return [$type, $match[0]];
            }
        }

        $match = [];
        if (str_ends_with(strtolower($path), '.php') || preg_match(self::PROBES, $target, $match)) {
            return ['probe', $match[0] ?? $path];
        }

        return null;
    }

    private function notify(string $onceKey, string $text): void
    {
        $budget = 'abuse-budget:'.now()->format('YmdHi');
        Cache::add($budget, 0, now()->addMinutes(1));
        if ((int) Cache::increment($budget) > self::PER_MINUTE) {
            return;
        }

        Telegram::alertOnce($onceKey, $text);
    }

    private static function probeLabel(string $type): string
    {
        return match ($type) {
            'tool' => 'ឧបករណ៍វាយប្រហារ (scanner tool)',
            'traversal' => 'ព្យាយាមអានឯកសារខាងក្រៅ (path traversal)',
            'injection' => 'ព្យាយាមចាក់កូដ (SQLi/XSS)',
            default => 'ស្កេនរករន្ធដោត (scanner probe)',
        };
    }

    private static function burstLabel(int $status): string
    {
        return match ($status) {
            401 => 'ការហៅ API ដោយគ្មាន ឬខុស token (401)',
            403 => 'ការព្យាយាមដោយគ្មានសិទ្ធិ (403)',
            429 => 'ការហៅលើសកំណត់ (429)',
            default => 'ការស្កេនផ្លូវមិនមាន (404 ច្រើន)',
        };
    }
}
