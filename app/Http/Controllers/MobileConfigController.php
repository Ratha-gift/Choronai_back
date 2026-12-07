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
                'action' => in_array($banner['action'] ?? 'none', ['category', 'product', 'link', 'catalog'], true)
                    ? $banner['action']
                    : 'none',
                'target' => (string) ($banner['target'] ?? ''),
            ])
            ->values()
            ->all();

        // E-catalog albums: only active albums with at least one picture.
        $albums = collect($mobile['catalog_albums'] ?? [])
            ->filter(fn ($album) => is_array($album) && $this->isActive($album, $today))
            ->map(fn ($album) => [
                'id' => (string) ($album['id'] ?? ''),
                'title' => (string) ($album['title'] ?? ''),
                'cover' => (string) ($album['cover'] ?? ''),
                'images' => collect($album['images'] ?? [])
                    ->filter(fn ($image) => is_string($image) && $image !== '')
                    ->values()
                    ->all(),
            ])
            ->filter(fn ($album) => count($album['images']) > 0)
            ->values()
            ->all();

        $phones = $this->links($mobile['support_phones'] ?? []);
        $telegrams = $this->links($mobile['support_telegrams'] ?? []);

        return [
            'shopName' => (string) ($system['site_name'] ?? $mobile['shop_name'] ?? 'Choronai'),
            'logo' => (string) ($system['logo'] ?? ''),
            'announcement' => (string) ($mobile['announcement'] ?? ''),
            // The single link still drives banners; the list drives support.
            'telegramUrl' => (string) ($mobile['telegram_url'] ?? '') ?: ($telegrams[0] ?? ''),
            'facebookUrl' => (string) ($mobile['facebook_url'] ?? ''),
            'supportPhones' => $phones,
            'supportTelegrams' => $telegrams,
            'pointsEnabled' => $this->yes($mobile['points_enabled'] ?? false),
            'showPromotions' => $this->yes($mobile['show_promotions'] ?? true),
            'showRecommended' => $this->yes($mobile['show_recommended'] ?? true),
            'showLatest' => $this->yes($mobile['show_latest'] ?? true),
            'banners' => $banners,
            'catalogAlbums' => $albums,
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

    /** Trimmed, non-empty entries of a stored list (support phones/links). */
    private function links(mixed $value): array
    {
        return collect(is_array($value) ? $value : [])
            ->filter(fn ($item) => is_string($item) && trim($item) !== '')
            ->map(fn ($item) => trim($item))
            ->values()
            ->all();
    }

    private function yes(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'yes', 'true', 'enable'], true);
    }
}
