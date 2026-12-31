<?php

namespace App\Console\Commands;

use App\Support\Telegram;
use Illuminate\Console\Command;

class TelegramSalesTest extends Command
{
    protected $signature = 'telegram:sales-test';

    protected $description = 'Send a test message to the sales report Telegram bot';

    public function handle(): int
    {
        if (! Telegram::salesEnabled()) {
            $this->error('Set TELEGRAM_SALES_BOT_TOKEN and TELEGRAM_SALES_CHAT_ID in .env first.');

            return self::FAILURE;
        }

        if (! Telegram::sendSales('✅ Choronai: ការជូនដំណឹងរបាយការណ៍លក់ Telegram ដំណើរការ។')) {
            $this->error('Telegram refused the message. Check the sales bot token and chat id.');

            return self::FAILURE;
        }

        $this->info('Sales test message sent.');

        return self::SUCCESS;
    }
}
