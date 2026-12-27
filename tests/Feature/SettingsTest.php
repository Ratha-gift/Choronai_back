<?php

namespace Tests\Feature;

class SettingsTest extends ApiTestCase
{
    public function test_settings_reads_need_a_settings_permission(): void
    {
        $this->actingAsUser('cashier01');
        $this->getJson('/api/v1/settings/pos')->assertForbidden();

        $this->actingAsUser('admin021');
        $this->getJson('/api/v1/settings/pos')->assertOk()->assertJsonPath('hasPin', false);
    }

    public function test_session_hours_are_clamped_when_saved(): void
    {
        $this->actingAsUser('admin021');
        $this->putJson('/api/v1/settings/system', [
            'adminSessionHours' => 100000,
            'staffSessionHours' => 0.01,
        ])->assertOk()
            ->assertJsonPath('adminSessionHours', 720)
            ->assertJsonPath('staffSessionHours', 0.25);
    }

    public function test_mobile_settings_keep_only_known_keys_and_banners(): void
    {
        $this->actingAsUser('admin021');
        $banners = collect(range(1, 25))->map(fn ($i) => [
            'id' => "b{$i}", 'title' => "Banner {$i}", 'action' => 'link', 'target' => 'https://example.com',
            'unexpected' => 'ignored',
        ])->all();

        $this->putJson('/api/v1/settings/mobile', [
            'announcement' => 'Hello',
            'not_a_mobile_key' => 'ignored',
            'banners' => $banners,
        ])->assertOk()
            ->assertJsonPath('announcement', 'Hello')
            ->assertJsonMissingPath('notAMobileKey');

        $saved = $this->getJson('/api/v1/settings/mobile')->assertOk()->json();
        $this->assertCount(20, $saved['banners']);
        $this->assertArrayNotHasKey('unexpected', $saved['banners'][0]);
    }

    public function test_inline_image_data_is_not_stored_in_the_audit_log(): void
    {
        $this->actingAsUser('admin021');
        $image = 'data:image/jpeg;base64,'.str_repeat('A', 200000);
        $this->putJson('/api/v1/settings/mobile', [
            'banners' => [[
                'id' => 'b1', 'title' => 'Sale', 'image' => $image,
            ]],
        ])->assertOk()->assertJsonPath('banners.0.image', $image);

        $log = \App\Models\AuditLog::where('entity', 'settings.mobile')->latest('id')->first();
        $this->assertSame('[image]', $log->after['banners'][0]['image']);
    }
}
