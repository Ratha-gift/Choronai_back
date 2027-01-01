<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ScaleDevice;

class ScaleTest extends ApiTestCase
{
    private function device(): string
    {
        return $this->postJson('/api/v1/scale/devices', [
            'name' => 'Front counter scale',
            'branch' => 'Central',
            'protocol' => 'tcp',
            'host' => '192.168.1.50',
            'port' => 9100,
            'enabled' => true,
        ])->assertCreated()->json('id');
    }

    public function test_device_pairing_and_plu_jobs(): void
    {
        $this->actingAsUser('admin021');
        $id = $this->device();

        $code = $this->postJson("/api/v1/scale/devices/{$id}/pair")
            ->assertOk()->json('pairingCode');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $token = $this->postJson('/api/v1/scale/bridge/pair', ['code' => $code])
            ->assertOk()->json('token');
        $this->assertIsString($token);
        $this->assertTrue(strlen($token) >= 40);
        // A pairing code is single-use.
        $this->postJson('/api/v1/scale/bridge/pair', ['code' => $code])->assertStatus(422);

        $this->product('MEAT-001')->update(['plu_code' => '7']);
        $expected = Product::whereNotNull('plu_code')->where('plu_code', '!=', '')->count();
        $queued = $this->postJson('/api/v1/scale/queue', ['deviceIds' => [$id]])->assertOk()->json();
        $this->assertSame(1, $queued['queued']);
        $this->assertSame($expected, $queued['items']);

        $jobs = $this->withToken($token)->getJson('/api/v1/scale/bridge/jobs')
            ->assertOk()->json('jobs');
        $this->assertCount(1, $jobs);
        $this->assertSame('plu', $jobs[0]['kind']);
        $plus = array_column($jobs[0]['payload']['items'], 'plu');
        $this->assertContains(7, $plus);

        $this->withToken($token)
            ->postJson("/api/v1/scale/bridge/jobs/{$jobs[0]['id']}/ack", ['status' => 'done'])
            ->assertOk();
        $this->assertSame('done', \App\Models\ScaleJob::find($jobs[0]['id'])->status);

        $this->withToken($token)->postJson('/api/v1/scale/bridge/heartbeat')->assertOk()->assertJsonPath('ok', true);
        $this->assertNotNull(ScaleDevice::find($id)->last_seen_at);
    }

    public function test_a_wrong_bridge_token_is_refused(): void
    {
        $this->withToken('not-a-real-token')->getJson('/api/v1/scale/bridge/jobs')->assertUnauthorized();
    }

    public function test_scale_devices_need_the_pos_settings_permission(): void
    {
        $this->actingAsUser('cashier01');
        $this->getJson('/api/v1/scale/devices')->assertForbidden();
        $this->actingAsUser('admin021');
        $this->getJson('/api/v1/scale/devices')->assertOk();
    }

    public function test_jinghan_jhma_device_is_accepted(): void
    {
        $this->actingAsUser('admin021');
        $this->postJson('/api/v1/scale/devices', [
            'name' => 'JingHan scale',
            'branch' => 'Central',
            'protocol' => 'jhma',
            'host' => 'C:\\JHMA',
            'enabled' => true,
        ])->assertCreated()
            ->assertJsonPath('protocol', 'jhma')
            ->assertJsonPath('host', 'C:\\JHMA');
    }

    public function test_cleared_inputs_fall_back_to_column_defaults(): void
    {
        $this->actingAsUser('admin021');
        $id = $this->postJson('/api/v1/scale/devices', [
            'name' => 'Serial scale',
            'branch' => '',
            'protocol' => 'rs232',
            'host' => '',
            'com_port' => '',
            'baud' => '',
            'enabled' => true,
        ])->assertCreated()->json('id');

        // Saving without re-sending Host (the way a cleared form does) must not abort.
        $this->patchJson("/api/v1/scale/devices/{$id}", [
            'name' => 'Serial scale',
            'protocol' => 'rs232',
            'enabled' => true,
        ])->assertOk()->assertJsonPath('host', '');
    }
}