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
}
