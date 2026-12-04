<?php

namespace App\Console\Commands;

use App\Support\Telegram;
use Illuminate\Console\Command;

class TelegramTest extends Command
{
    protected $signature = 'telegram:test';

    protected $description = 'Send a test alert to the configured Telegram chat';

    public function handle(): int
    {
        if (! config('services.telegram.bot_token') || ! config('services.telegram.chat_id')) {
            $this->error('Set TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID in .env first.');

            return self::FAILURE;
        }

        if (! Telegram::send('✅ Choronai: ការជូនដំណឹង Telegram ដំណើរការ។')) {
            $this->error('Telegram refused the message. Check the bot token and chat id.');

            return self::FAILURE;
        }

        $this->info('Test message sent.');

        return self::SUCCESS;
    }
}
