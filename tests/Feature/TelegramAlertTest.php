<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class TelegramAlertTest extends ApiTestCase
{
    private function configureBot(): void
    {
        config()->set('services.telegram.bot_token', 'test-token');
        config()->set('services.telegram.chat_id', '12345');
    }

    public function test_a_locked_account_alerts_telegram(): void
    {
        $this->configureBot();
        Http::fake();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])
            ->assertStatus(429);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bottest-token/sendMessage')
            && $request['chat_id'] === '12345'
            && str_contains((string) $request['text'], 'cashier01'));
    }

    public function test_a_blocked_address_alerts_telegram_once(): void
    {
        $this->configureBot();
        Http::fake();

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => "nobody{$attempt}", 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'admin021', 'password' => 'admin123'])
            ->assertStatus(429);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains((string) $request['text'], 'admin021'));
    }

    public function test_nothing_is_sent_when_the_bot_is_not_configured(): void
    {
        Http::fake();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])
            ->assertStatus(429);

        Http::assertNothingSent();
    }
}
