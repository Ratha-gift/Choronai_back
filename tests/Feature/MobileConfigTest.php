<?php

namespace Tests\Feature;

class MobileConfigTest extends ApiTestCase
{
    public function test_mobile_config_requires_a_token(): void
    {
        $this->getJson('/api/v1/mobile/config')->assertUnauthorized();
    }

    public function test_mobile_config_returns_only_the_banners_that_are_running(): void
    {
        $this->actingAsUser('admin021');

        $this->putJson('/api/v1/settings/mobile', [
            'announcement' => 'New lamb today',
            'pointsEnabled' => true,
            'showRecommended' => false,
            'banners' => [
                ['id' => 'a', 'title' => 'Running link', 'action' => 'link', 'target' => 'https://t.me/x', 'active' => true, 'start' => '', 'end' => ''],
                ['id' => 'b', 'title' => 'Switched off', 'action' => 'none', 'target' => '', 'active' => false, 'start' => '', 'end' => ''],
                ['id' => 'c', 'title' => 'Starts tomorrow', 'action' => 'none', 'target' => '', 'active' => true, 'start' => now()->addDay()->toDateString(), 'end' => ''],
                ['id' => 'd', 'title' => 'Running category', 'action' => 'category', 'target' => 'BEEF', 'active' => true, 'start' => now()->subDay()->toDateString(), 'end' => now()->addDay()->toDateString()],
            ],
        ])->assertOk();

        $this->getJson('/api/v1/mobile/config')
            ->assertOk()
            ->assertJsonPath('announcement', 'New lamb today')
            ->assertJsonPath('pointsEnabled', true)
            ->assertJsonPath('showRecommended', false)
            ->assertJsonPath('showPromotions', true)
            ->assertJsonCount(2, 'banners')
            ->assertJsonPath('banners.0.id', 'a')
            ->assertJsonPath('banners.1.id', 'd')
            ->assertJsonPath('banners.1.target', 'BEEF');
    }

    public function test_support_phones_and_telegram_accounts_are_lists(): void
    {
        $this->actingAsUser('admin021');

        $this->putJson('/api/v1/settings/mobile', [
            'telegramUrl' => '',
            'supportPhones' => ['012 345 678', ' ', '098 765 432'],
            'supportTelegrams' => ['https://t.me/choronai1', '', 'https://t.me/choronai2'],
        ])->assertOk();

        $this->getJson('/api/v1/mobile/config')
            ->assertOk()
            ->assertJsonPath('supportPhones', ['012 345 678', '098 765 432'])
            ->assertJsonPath('supportTelegrams', ['https://t.me/choronai1', 'https://t.me/choronai2'])
            ->assertJsonPath('telegramUrl', 'https://t.me/choronai1');
    }

    public function test_staff_cannot_change_the_mobile_settings(): void
    {
        $this->actingAsUser('cashier01');

        $this->putJson('/api/v1/settings/mobile', ['announcement' => 'x'])->assertForbidden();
    }
}
