<?php

namespace Tests\Feature;

use App\Jobs\SendPushBroadcast;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

class MobilePushTest extends ApiTestCase
{
    private function customer(): Customer
    {
        return Customer::where('code', 'CUS0002')->firstOrFail();
    }

    private function token(string $token, string $platform = 'android'): DeviceToken
    {
        $customer = $this->customer();

        return DeviceToken::create([
            'owner_type' => $customer->getMorphClass(),
            'owner_id' => $customer->id,
            'token' => $token,
            'platform' => $platform,
        ]);
    }

    public function test_a_customer_registers_and_removes_a_device_token(): void
    {
        $customer = $this->customer();
        $token = $customer->createToken('test', ['customer'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/mobile/customer/device-token', [
            'token' => 'ExponentPushToken[abc]',
            'platform' => 'ios',
        ])->assertNoContent();

        $row = DeviceToken::where('token', 'ExponentPushToken[abc]')->firstOrFail();
        $this->assertSame($customer->getMorphClass(), $row->owner_type);
        $this->assertSame($customer->id, $row->owner_id);
        $this->assertSame('ios', $row->platform);
        $this->assertNotNull($row->last_seen_at);

        // The app sends the token in the query string of the DELETE request.
        $this->withToken($token)->deleteJson(
            '/api/v1/mobile/customer/device-token?token='.urlencode('ExponentPushToken[abc]'),
        )->assertNoContent();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_a_staff_device_registers_on_the_staff_route(): void
    {
        $user = $this->actingAsUser('cashier01');

        $this->postJson('/api/v1/mobile/device-token', [
            'token' => 'ExponentPushToken[staff]',
        ])->assertNoContent();

        $row = DeviceToken::firstOrFail();
        $this->assertSame($user->getMorphClass(), $row->owner_type);
        $this->assertSame($user->id, $row->owner_id);
        $this->assertSame('unknown', $row->platform);
    }

    public function test_disabling_a_staff_member_forgets_their_phone(): void
    {
        $user = $this->actingAsUser('cashier01');
        $this->postJson('/api/v1/mobile/device-token', [
            'token' => 'ExponentPushToken[staff]',
        ])->assertNoContent();
        $this->assertDatabaseCount('device_tokens', 1);

        $user->update(['status' => 'inactive']);

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_another_account_cannot_remove_someone_elses_token(): void
    {
        $this->token('ExponentPushToken[abc]');
        Sanctum::actingAs($this->actingAsUser('cashier01'));

        $this->deleteJson('/api/v1/mobile/device-token', [
            'token' => 'ExponentPushToken[abc]',
        ])->assertNoContent();

        $this->assertDatabaseCount('device_tokens', 1);
    }

    public function test_only_staff_with_mobile_settings_can_broadcast(): void
    {
        $payload = ['title' => 'Hi', 'body' => 'Hello'];

        $this->actingAsUser('cashier01');
        $this->postJson('/api/v1/mobile/broadcast', $payload)->assertForbidden();
        $this->getJson('/api/v1/mobile/broadcasts')->assertForbidden();
    }

    public function test_an_admin_broadcast_is_queued_and_listed(): void
    {
        Queue::fake();
        $this->actingAsUser('admin021');

        $this->postJson('/api/v1/mobile/broadcast', [
            'title' => 'Promotion',
            'body' => 'Today only',
        ])->assertStatus(202)
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('title', 'Promotion');

        Queue::assertPushed(SendPushBroadcast::class);
        $this->assertDatabaseCount('push_broadcasts', 1);

        $this->token('ExponentPushToken[abc]');
        $this->getJson('/api/v1/mobile/broadcasts')->assertOk()
            ->assertJsonPath('tokenCount', 1)
            ->assertJsonPath('items.0.title', 'Promotion');
    }

    public function test_the_send_counts_tickets_and_forgets_dead_tokens(): void
    {
        $this->token('ExponentPushToken[live]');
        $this->token('ExponentPushToken[dead]', 'ios');

        Http::fake(function ($request) {
            $messages = $request->data();

            return Http::response(['data' => array_map(
                fn (array $message) => str_contains($message['to'], 'dead')
                    ? ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]
                    : ['status' => 'ok', 'id' => 'ticket'],
                $messages,
            )]);
        });

        $broadcast = PushBroadcast::create([
            'title' => 'Hi',
            'body' => 'There',
            'status' => 'queued',
        ]);

        (new SendPushBroadcast($broadcast->id))->handle();

        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(1, $broadcast->sent_count);
        $this->assertSame(1, $broadcast->failed_count);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'ExponentPushToken[dead]']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'ExponentPushToken[live]']);
    }

    public function test_disabling_a_customer_forgets_their_devices(): void
    {
        $customer = $this->customer();
        $customer->update(['mobile_enabled' => true]);
        $this->token('ExponentPushToken[abc]');

        $customer->update(['mobile_enabled' => false]);

        $this->assertDatabaseCount('device_tokens', 0);
    }
}
