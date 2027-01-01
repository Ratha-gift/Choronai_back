<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Warehouse;
use App\Support\Settings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TelegramDailyReportTest extends ApiTestCase
{
    private function configureBot(): void
    {
        config()->set('services.telegram.sales_bot_token', 'test-sales-token');
        config()->set('services.telegram.sales_chat_id', '67890');
    }

    private function insertSale(string $warehouseId, string $reference, string $dateUtc, int $grandTotal, int $paid): void
    {
        DB::table('sales')->insert([
            'id' => (string) Str::uuid(),
            'reference' => $reference,
            'date' => $dateUtc,
            'warehouse_id' => $warehouseId,
            'total' => $grandTotal,
            'order_tax' => 0,
            'discount' => 0,
            'shipping' => 0,
            'grand_total' => $grandTotal,
            'paid' => $paid,
            'payment_status' => $paid >= $grandTotal ? 'paid' : ($paid > 0 ? 'partial' : 'due'),
            'status' => 'completed',
            'returned' => 0,
            'payment_method' => 'Cash',
            'needs_review' => false,
            'review_reason' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertReturn(string $warehouseId, string $reference, string $dateUtc, int $amount): void
    {
        DB::table('sale_returns')->insert([
            'id' => (string) Str::uuid(),
            'reference' => $reference,
            'date' => $dateUtc,
            'warehouse_id' => $warehouseId,
            'total' => $amount,
            'order_tax' => 0,
            'discount' => 0,
            'shipping' => 0,
            'grand_total' => $amount,
            'paid' => $amount,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_report_lists_every_branch_for_the_phnom_penh_day(): void
    {
        $this->configureBot();
        Http::fake();
        Settings::put('system', ['defaultCurrency' => 'KHR']);

        $central = $this->warehouse('CEN');
        $north = Branch::create(['name' => 'North', 'name_km' => 'សាខាខាងជើង']);
        $northWarehouse = Warehouse::create([
            'code' => 'NOR',
            'name' => 'North warehouse',
            'type' => 'branch',
            'branch_id' => $north->id,
        ]);

        // Phnom Penh is UTC+7: the report day is 2026-01-14 17:00 UTC to
        // 2026-01-15 17:00 UTC.
        $this->insertSale($central->id, 'SALE-TEST-1', '2026-01-15 02:00:00', 41000, 41000);
        $this->insertSale($central->id, 'SALE-TEST-2', '2026-01-15 16:30:00', 82000, 41000);
        $this->insertSale($central->id, 'SALE-TEST-3', '2026-01-15 17:30:00', 99900, 99900);
        $this->insertSale($northWarehouse->id, 'SALE-TEST-4', '2026-01-14 09:00:00', 88800, 88800);
        $this->insertReturn($central->id, 'RET-TEST-1', '2026-01-15 08:00:00', 4100);

        $this->artisan('telegram:daily-sales-report', ['--date' => '2026-01-15'])
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $text = (string) $request['text'];

            return str_contains($request->url(), '/bottest-sales-token/sendMessage')
                && $request['chat_id'] === '67890'
                && str_contains($text, '15/01/2026')
                && str_contains($text, 'Central')
                && str_contains($text, 'North')
                && str_contains($text, 'គ្មានលក់')
                && str_contains($text, 'វិក័យបត្រ: 2')
                && str_contains($text, 'លក់សរុប: $30.00')
                && str_contains($text, 'ត្រឡប់: $1.00')
                && str_contains($text, 'លក់សុទ្ធ: $29.00')
                && str_contains($text, 'បង់រួច: $19.00')
                && str_contains($text, 'នៅខ្វះ: $10.00');
        });
    }

    public function test_today_option_reports_the_current_phnom_penh_day(): void
    {
        $this->configureBot();
        Http::fake();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-01-15 21:30:00', 'Asia/Phnom_Penh'));

        $central = $this->warehouse('CEN');
        $this->insertSale($central->id, 'SALE-TODAY-1', '2026-01-15 02:00:00', 41000, 41000);
        $this->insertSale($central->id, 'SALE-TODAY-2', '2026-01-14 02:00:00', 41000, 41000);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('telegram:daily-sales-report', [
            '--today' => true,
            '--dry-run' => true,
        ]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('15/01/2026', $output);
        $this->assertStringContainsString('$10.00', $output);
        $this->assertStringNotContainsString('$20.00', $output);
        Http::assertNothingSent();
    }

    public function test_dry_run_prints_without_sending(): void
    {
        $this->configureBot();
        Http::fake();

        $this->artisan('telegram:daily-sales-report', [
            '--date' => '2026-01-15',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('សរុបទាំងអស់')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_report_does_not_use_the_security_bot(): void
    {
        config()->set('services.telegram.bot_token', 'security-token');
        config()->set('services.telegram.chat_id', '12345');
        Http::fake();

        $this->artisan('telegram:daily-sales-report', ['--date' => '2026-01-15'])
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_sales_test_command_uses_only_the_sales_bot(): void
    {
        $this->configureBot();
        Http::fake();

        $this->artisan('telegram:sales-test')->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bottest-sales-token/sendMessage')
            && $request['chat_id'] === '67890');
    }
}
