<?php

namespace Tests\Feature;

/**
 * GET /api/v1/health is the one endpoint that answers without signing in, so
 * uptime checks and the load balancer can use it. It must not leak anything
 * beyond "the app and the database answer".
 */
class HealthTest extends ApiTestCase
{
    public function test_health_answers_without_signing_in(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson(['ok' => true]);
    }
}
