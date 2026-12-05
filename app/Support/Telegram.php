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
        return (string) config('services.telegram.bot_token') !== ''
            && (string) config('services.telegram.chat_id') !== '';
    }

    public static function send(string $text): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $token = (string) config('services.telegram.bot_token');
        $chat = (string) config('services.telegram.chat_id');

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
