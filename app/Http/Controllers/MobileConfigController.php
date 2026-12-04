<?php

namespace App\Http\Controllers;

use App\Support\Settings;

/** What the customer app renders: banners, links and home-screen switches. */
class MobileConfigController extends Controller
{
    public function __invoke()
    {
        $system = Settings::public('system');
        $mobile = Settings::public('mobile');
        $today = now()->toDateString();

        $banners = collect($mobile['banners'] ?? [])
            ->filter(fn ($banner) => is_array($banner) && $this->isActive($banner, $today))
            ->map(fn ($banner) => [
                'id' => (string) ($banner['id'] ?? ''),
                'title' => (string) ($banner['title'] ?? ''),
                'subtitle' => (string) ($banner['subtitle'] ?? ''),
                'image' => (string) ($banner['image'] ?? ''),
                'action' => in_array($banner['action'] ?? 'none', ['category', 'product', 'link'], true)
                    ? $banner['action']
                    : 'none',
                'target' => (string) ($banner['target'] ?? ''),
            ])
            ->values()
            ->all();

        return [
            'shopName' => (string) ($system['site_name'] ?? $mobile['shop_name'] ?? 'Choronai'),
            'logo' => (string) ($system['logo'] ?? ''),
            'announcement' => (string) ($mobile['announcement'] ?? ''),
            'telegramUrl' => (string) ($mobile['telegram_url'] ?? ''),
            'facebookUrl' => (string) ($mobile['facebook_url'] ?? ''),
            'pointsEnabled' => $this->yes($mobile['points_enabled'] ?? false),
            'showPromotions' => $this->yes($mobile['show_promotions'] ?? true),
            'showRecommended' => $this->yes($mobile['show_recommended'] ?? true),
            'showLatest' => $this->yes($mobile['show_latest'] ?? true),
            'banners' => $banners,
        ];
    }

    private function isActive(array $banner, string $today): bool
    {
        if (! $this->yes($banner['active'] ?? true)) {
            return false;
        }
        $start = (string) ($banner['start'] ?? '');
        $end = (string) ($banner['end'] ?? '');

        return ($start === '' || $start <= $today) && ($end === '' || $end >= $today);
    }

    private function yes(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'yes', 'true', 'enable'], true);
    }
}
