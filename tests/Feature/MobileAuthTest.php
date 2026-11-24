<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileAuthTest extends ApiTestCase
{
    private function login(array $payload = [])
    {
        return $this->postJson('/api/v1/mobile/login', [
            'username' => 'admin@example.com',
            'password' => 'admin123',
            'remember' => true,
            ...$payload,
        ]);
    }

    public function test_mobile_login_returns_a_bearer_token_and_the_user(): void
    {
        $response = $this->login()->assertOk()
            // ConvertCase sends token_type as tokenType on the wire.
            ->assertJsonPath('tokenType', 'Bearer')
            ->assertJsonPath('user.username', 'admin021');

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_mobile_me_requires_a_token_and_returns_the_signed_in_user(): void
    {
        $this->getJson('/api/v1/mobile/me')->assertUnauthorized();

        $token = $this->login()->json('token');
        $this->withToken($token)->getJson('/api/v1/mobile/me')
            ->assertOk()
            ->assertJsonPath('username', 'admin021')
            ->assertJsonPath('group', 'Owner');
    }

    public function test_mobile_logout_revokes_only_the_token_that_called_it(): void
    {
        $first = $this->login()->json('token');
        $second = $this->login()->json('token');

        $this->withToken($first)->postJson('/api/v1/mobile/logout')->assertNoContent();
        $this->assertSame(1, DB::table('personal_access_tokens')->count());

        // The app instance caches the resolved guard between test requests;
        // a real HTTP request starts fresh.
        $this->app['auth']->forgetGuards();

        $this->withToken($first)->getJson('/api/v1/mobile/me')->assertUnauthorized();
        $this->withToken($second)->getJson('/api/v1/mobile/me')->assertOk();
    }

    public function test_mobile_login_refuses_wrong_passwords_and_inactive_users(): void
    {
        $this->login(['password' => 'nope'])->assertStatus(422);

        $token = $this->login(['username' => 'cashier01', 'password' => 'cashier123'])->json('token');
        User::where('username', 'cashier01')->update(['status' => 'inactive']);

        $this->withToken($token)->getJson('/api/v1/mobile/me')->assertUnauthorized();
        $this->login(['username' => 'cashier01', 'password' => 'cashier123'])->assertForbidden();
    }
}
