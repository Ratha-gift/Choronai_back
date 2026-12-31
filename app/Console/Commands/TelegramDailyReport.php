<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Support\Settings;
use App\Support\Telegram;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TelegramDailyReport extends Command
{
    protected $signature = 'telegram:daily-sales-report
        {--date= : Day to report (YYYY-MM-DD, Asia/Phnom_Penh); defaults to yesterday}
        {--dry-run : Print the report instead of sending it to Telegram}';

    protected $description = "Send the previous day's sales summary for every branch to Telegram";

    public function handle(): int
    {
        $timezone = 'Asia/Phnom_Penh';
        $rawDate = trim((string) $this->option('date'));
        if ($rawDate !== '') {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate, $timezone);
            if (! $day || $day->format('Y-m-d') !== $rawDate) {
                $this->error('Use --date=YYYY-MM-DD.');

                return self::FAILURE;
            }
            $day = $day->startOfDay();
        } else {
            $day = CarbonImmutable::now($timezone)->subDay()->startOfDay();
        }

        $from = $day->utc()->format('Y-m-d H:i:s');
        $to = $day->addDay()->utc()->format('Y-m-d H:i:s');

        $sales = DB::table('sales')
            ->join('warehouses', 'warehouses.id', '=', 'sales.warehouse_id')
            ->whereNull('sales.deleted_at')
            ->where('sales.date', '>=', $from)
            ->where('sales.date', '<', $to)
            ->groupBy('warehouses.branch_id')
            ->selectRaw('warehouses.branch_id as branch_id, COUNT(*) as invoices, COALESCE(SUM(sales.grand_total), 0) as gross, COALESCE(SUM(sales.paid), 0) as paid')
            ->get()
            ->keyBy(fn ($row) => (string) $row->branch_id);

        $returns = DB::table('sale_returns')
            ->join('warehouses', 'warehouses.id', '=', 'sale_returns.warehouse_id')
            ->whereNull('sale_returns.deleted_at')
            ->where('sale_returns.date', '>=', $from)
            ->where('sale_returns.date', '<', $to)
            ->groupBy('warehouses.branch_id')
            ->selectRaw('warehouses.branch_id as branch_id, COALESCE(SUM(sale_returns.grand_total), 0) as returned')
            ->get()
            ->keyBy(fn ($row) => (string) $row->branch_id);

        $allBranches = Branch::query()->orderBy('name')->get();
        $rows = [];
        foreach ($allBranches as $branch) {
            if (($branch->kind ?? 'branch') === 'branch') {
                $rows[(string) $branch->id] = $branch->name ?: ($branch->name_km ?: 'Branch');
            }
        }
        $extraIds = $sales->keys()->merge($returns->keys())
            ->filter(fn ($id) => $id !== '' && ! array_key_exists($id, $rows))
            ->unique();
        foreach ($extraIds as $id) {
            $branch = $allBranches->firstWhere('id', $id);
            $rows[(string) $id] = $branch?->name ?: 'គ្មានសាខា';
        }
        if (! array_key_exists('', $rows) && ($sales->has('') || $returns->has(''))) {
            $rows[''] = 'គ្មានសាខា';
        }

        $currency = strtoupper((string) Settings::get('system', 'defaultCurrency', 'KHR'));
        $rate = Settings::usdRate();
        $money = function (int $riel) use ($currency, $rate): string {
            $sign = $riel < 0 ? '-' : '';
            $amount = abs($riel);
            if ($currency === 'USD') {
                return $sign.'$'.number_format($amount / max(1.0, $rate), 2);
            }

            return $sign.number_format($amount).' ៛';
        };

        $lines = [
            '📊 របាយការណ៍លក់ប្រចាំថ្ងៃ',
            '📅 '.$day->format('d/m/Y'),
            '',
        ];
        $totals = ['invoices' => 0, 'gross' => 0, 'returned' => 0, 'paid' => 0];
        if ($rows === []) {
            $lines[] = 'គ្មានសាខា';
        }
        foreach ($rows as $id => $name) {
            $sale = $sales->get($id);
            $refund = $returns->get($id);
            $invoices = (int) ($sale->invoices ?? 0);
            $gross = (int) ($sale->gross ?? 0);
            $paid = (int) ($sale->paid ?? 0);
            $returned = (int) ($refund->returned ?? 0);
            $totals['invoices'] += $invoices;
            $totals['gross'] += $gross;
            $totals['returned'] += $returned;
            $totals['paid'] += $paid;

            $lines[] = "🏪 {$name}";
            if ($invoices === 0 && $returned === 0) {
                $lines[] = 'គ្មានលក់';
            } else {
                $netSales = $gross - $returned;
                $netPaid = $paid - $returned;
                $balance = $netSales - $netPaid;
                $lines[] = "វិក័យបត្រ: {$invoices}";
                $lines[] = 'លក់សរុប: '.$money($gross);
                $lines[] = 'ត្រឡប់: '.$money($returned);
                $lines[] = 'លក់សុទ្ធ: '.$money($netSales);
                $lines[] = 'បង់រួច: '.$money($netPaid);
                $lines[] = 'នៅខ្វះ: '.$money($balance);
            }
            $lines[] = '';
        }

        $totalNetSales = $totals['gross'] - $totals['returned'];
        $totalNetPaid = $totals['paid'] - $totals['returned'];
        $lines[] = '📌 សរុបទាំងអស់';
        $lines[] = "វិក័យបត្រ: {$totals['invoices']}";
        $lines[] = 'លក់សរុប: '.$money($totals['gross']);
        $lines[] = 'ត្រឡប់: '.$money($totals['returned']);
        $lines[] = 'លក់សុទ្ធ: '.$money($totalNetSales);
        $lines[] = 'បង់រួច: '.$money($totalNetPaid);
        $lines[] = 'នៅខ្វះ: '.$money($totalNetSales - $totalNetPaid);

        $text = implode("\n", $lines);
        if ($this->option('dry-run')) {
            $this->line($text);

            return self::SUCCESS;
        }
        if (! Telegram::salesEnabled()) {
            $this->error('Set TELEGRAM_SALES_BOT_TOKEN and TELEGRAM_SALES_CHAT_ID in .env first.');

            return self::FAILURE;
        }
        foreach ($this->chunks($text) as $chunk) {
            if (! Telegram::sendSales($chunk)) {
                $this->error('Telegram refused the report. Check the sales bot token and chat id.');

                return self::FAILURE;
            }
        }
        $this->info('Daily report sent.');

        return self::SUCCESS;
    }

    /** Telegram rejects messages over 4096 characters. */
    private function chunks(string $text, int $limit = 4000): array
    {
        $chunks = [];
        $current = '';
        foreach (explode("\n\n", $text) as $section) {
            $candidate = $current === '' ? $section : $current."\n\n".$section;
            if ($current !== '' && mb_strlen($candidate) > $limit) {
                $chunks[] = $current;
                $current = $section;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
