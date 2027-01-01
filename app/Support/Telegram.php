<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends short alert messages to the shop's Telegram bot. Configured with
 * TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID; empty values mean "disabled".
 * Nothing here ever throws, so a Telegram outage cannot break sign-in.
 */
class Telegram
{
    /** Sends at most one alert per key every 10 minutes (no flood). */
    public static function alertOnce(string $onceKey, string $text): void
    {
        if (! Cache::add('telegram-alert:'.$onceKey, true, now()->addMinutes(10))) {
            return;
        }

        self::send($text);
    }

    public static function enabled(): bool
    {
        return self::configured('bot_token', 'chat_id');
    }

    public static function salesEnabled(): bool
    {
        return self::configured('sales_bot_token', 'sales_chat_id');
    }

    public static function send(string $text): bool
    {
        return self::post('bot_token', 'chat_id', $text);
    }

    public static function sendSales(string $text): bool
    {
        return self::post('sales_bot_token', 'sales_chat_id', $text);
    }

    private static function configured(string $tokenKey, string $chatKey): bool
    {
        return (string) config('services.telegram.'.$tokenKey) !== ''
            && (string) config('services.telegram.'.$chatKey) !== '';
    }

    private static function post(string $tokenKey, string $chatKey, string $text): bool
    {
        if (! self::configured($tokenKey, $chatKey)) {
            return false;
        }
        $token = (string) config('services.telegram.'.$tokenKey);
        $chat = (string) config('services.telegram.'.$chatKey);

        try {
            // The token is part of the URL, so never log the failed request.
            return Http::timeout(3)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chat,
                'text' => $text,
                'disable_web_page_preview' => true,
            ])->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
