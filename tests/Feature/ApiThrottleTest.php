<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\Sanctum;

class ApiThrottleTest extends ApiTestCase
{
    public function test_a_signed_in_device_is_capped_at_240_calls_a_minute(): void
    {
        Sanctum::actingAs(User::where('username', 'admin021')->firstOrFail());

        for ($i = 0; $i < 240; $i++) {
            $this->getJson('/api/v1/auth/me')->assertOk();
        }

        $this->getJson('/api/v1/auth/me')
            ->assertStatus(429)
            ->assertJsonStructure(['message']);
    }
}
