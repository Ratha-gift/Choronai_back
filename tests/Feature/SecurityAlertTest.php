<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class SecurityAlertTest extends ApiTestCase
{
    private function configureBot(): void
    {
        config()->set('services.telegram.bot_token', 'test-token');
        config()->set('services.telegram.chat_id', '12345');
        Http::fake();
    }

    private function sentText(): string
    {
        $text = '';
        Http::assertSent(function (Request $request) use (&$text) {
            $text .= (string) $request['text'];

            return true;
        });

        return $text;
    }

    public function test_a_scanner_tool_is_named_in_the_alert(): void
    {
        $this->configureBot();

        $this->getJson('/.env', ['User-Agent' => 'sqlmap/1.8.2#stable'])
            ->assertNotFound();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains((string) $request['text'], 'ឧបករណ៍វាយប្រហារ')
            && str_contains((string) $request['text'], 'sqlmap')
            && str_contains((string) $request['text'], 'HTTP 404'));
    }

    public function test_an_injection_attempt_in_the_query_is_reported(): void
    {
        $this->configureBot();

        $this->getJson('/api/v1/products?search='.rawurlencode("x' union select 1,2 --"))
            ->assertStatus(401);

        Http::assertSent(fn (Request $request) => str_contains((string) $request['text'], 'ព្យាយាមចាក់កូដ')
            && str_contains((string) $request['text'], 'union select'));
    }

    public function test_a_path_traversal_attempt_is_reported(): void
    {
        $this->configureBot();

        $this->getJson('/api/v1/products?file='.rawurlencode('../../etc/passwd'))
            ->assertStatus(401);

        Http::assertSent(fn (Request $request) => str_contains((string) $request['text'], 'path traversal'));
    }

    public function test_an_unauthorised_burst_is_summarised_once(): void
    {
        $this->configureBot();

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $this->getJson('/api/v1/products')->assertUnauthorized();
        }

        Http::assertSentCount(1);
        $text = $this->sentText();
        $this->assertStringContainsString('401', $text);
        $this->assertStringContainsString('15 ដង / 10 នាទី', $text);
    }

    public function test_a_login_alert_names_the_path_and_attempt_count(): void
    {
        $this->configureBot();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])
            ->assertStatus(429);

        Http::assertSentCount(1);
        $text = $this->sentText();
        $this->assertStringContainsString('POST api/v1/auth/login', $text);
        $this->assertStringContainsString('ចំនួន: 5 ដង/នាទី', $text);
        $this->assertStringContainsString('ឧបករណ៍:', $text);
    }

    public function test_nothing_is_sent_when_the_bot_is_not_configured(): void
    {
        Http::fake();

        $this->getJson('/.env', ['User-Agent' => 'nikto/2.5'])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_cloudflare_edge_address_yields_the_real_client_ip(): void
    {
        $this->configureBot();

        // The edge is the peer; Caddy appends it to Cloudflare's own XFF.
        $this->withServerVariables(['REMOTE_ADDR' => '172.70.10.10']);
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.9, 172.70.10.10']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])
            ->assertStatus(429);

        $text = $this->sentText();
        $this->assertStringContainsString('IP: 203.0.113.9', $text);
        $this->assertStringNotContainsString('IP: 172.70.10.10', $text);
    }

    public function test_a_direct_caller_cannot_spoof_the_client_ip(): void
    {
        $this->configureBot();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->withHeaders(['X-Forwarded-For' => '10.9.9.9']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'nope'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'cashier01', 'password' => 'cashier123'])
            ->assertStatus(429);

        $text = $this->sentText();
        $this->assertStringContainsString('IP: 198.51.100.7', $text);
        $this->assertStringNotContainsString('IP: 10.9.9.9', $text);
    }
}
