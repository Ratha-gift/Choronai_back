<?php

namespace App\Support;

use App\Models\Currency;
use App\Models\Setting;
use Illuminate\Support\Facades\Hash;

/**
 * System and POS settings. Keys follow the frontend form
 * (src/features/settings/definitions.ts) in snake_case. Only the values the
 * server needs have defaults here; the frontend fills the rest.
 */
class Settings
{
    public const DEFAULTS = [
        'system' => [
            'over_selling' => 'yes',
            'reference_format' => 'year-month',
            'reference_reset' => 'year',
            'sale_prefix' => 'SALE',
            'online_order_prefix' => 'ONL',
            'online_orders_enabled' => 'enable',
            'return_sale_prefix' => 'SR',
            'stock_receive_prefix' => 'SRC',
            'stock_issue_prefix' => 'SIS',
            'adjustment_prefix' => 'ADJ',
            'customer_prefix' => 'CUS',
            'customer_spent' => 10000,
            'customer_points' => 1,
        ],
        'pos' => [],
        // Settings → Scale: the PLU push and the weight-label barcode rule.
        // barcode_prefix + plu_digits + weight_digits make the label code; the
        // POS reads it back and takes the weight as the quantity.
        'scale' => [
            'scale_enabled' => false,
            'barcode_prefix' => '20',
            'plu_digits' => 5,
            'weight_digits' => 5,
            'weight_decimals' => 3,
        ],
        // What the customer app shows, edited in Settings → Mobile App.
        'mobile' => [
            'shop_name' => 'Choronai',
            'announcement' => '',
            'telegram_url' => '',
            'facebook_url' => '',
            // Contact & Support in the app: separate lists, one row each.
            'support_phones' => [],
            'support_telegrams' => [],
            'points_enabled' => false,
            'show_promotions' => true,
            'show_recommended' => true,
            'show_latest' => true,
            'banners' => [],
            // E-catalog albums: pictures uploaded in Settings → Mobile App.
            'catalog_albums' => [],
        ],
    ];

    /** Keys that are stored but never sent back to the browser. */
    public const SECRET = ['pin_code'];

    public static function all(string $scope): array
    {
        $saved = Setting::find($scope)?->values ?? [];

        return [...self::DEFAULTS[$scope] ?? [], ...$saved];
    }

    public static function get(string $scope, string $key, mixed $default = null): mixed
    {
        return self::all($scope)[$key] ?? $default;
    }

    public static function put(string $scope, array $values): array
    {
        $current = Setting::find($scope)?->values ?? [];
        $merged = [...$current, ...$values];

        // The POS PIN is shared by the sales staff and kept only as a slow
        // hash (bcrypt). It is checked on the server; the browser never
        // receives it, so its PIN field is empty on every save: empty keeps
        // the PIN. remove_pin: true takes it away.
        unset($merged['pin_code'], $merged['remove_pin']);
        if (! empty($values['remove_pin'])) {
            unset($merged['pin_hash'], $merged['pin_salt']);
        } elseif (array_key_exists('pin_code', $values) && (string) $values['pin_code'] !== '') {
            $merged['pin_hash'] = self::pinHash((string) $values['pin_code']);
            unset($merged['pin_salt']); // legacy salted SHA-256
        }

        Setting::updateOrCreate(['scope' => $scope], ['values' => $merged]);

        return self::public($scope);
    }

    /** What the browser may see: no PIN, only whether one is set. */
    public static function public(string $scope): array
    {
        $values = self::all($scope);
        if ($scope === 'pos') {
            $values['has_pin'] = isset($values['pin_hash']);
            unset($values['pin_hash'], $values['pin_salt']);
        }

        return collect($values)->except(self::SECRET)->all();
    }

    /**
     * Scale labels were saved as booleans by the old direct settings form;
     * the workspace keeps the form's enable/disable strings. Accept both.
     */
    public static function scaleEnabled(array $values): bool
    {
        $value = $values['scale_enabled'] ?? false;
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'enable', 'enabled', 'yes', 'on'], true);
    }

    /** Settings → System Settings → Online Orders switch; missing means on. */
    public static function onlineOrdersEnabled(?array $values = null): bool
    {
        $values ??= self::all('system');
        $value = $values['online_orders_enabled'] ?? 'enable';
        if (is_bool($value)) {
            return $value;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'disable', 'disabled', 'no', 'off'], true);
    }

    public static function pinHash(string $pin): string
    {
        return Hash::make($pin);
    }

    /**
     * A shared PIN is the only lock on deleting an order, so it fails
     * closed when none is set. PINs saved before the slow-hash upgrade are
     * still salted SHA-256: accept them once, then store the bcrypt hash.
     */
    public static function checkPin(string $pin): bool
    {
        $pos = self::all('pos');
        $hash = (string) ($pos['pin_hash'] ?? '');
        if ($hash === '') {
            return false;
        }

        if (str_starts_with($hash, '$2y$') || str_starts_with($hash, '$2a$') || str_starts_with($hash, '$argon2')) {
            return Hash::check($pin, $hash);
        }

        $salt = (string) ($pos['pin_salt'] ?? '');
        if ($salt === '' || ! hash_equals($hash, hash('sha256', "choronai-pin:{$salt}:{$pin}"))) {
            return false;
        }

        $upgraded = $pos;
        $upgraded['pin_hash'] = Hash::make($pin);
        unset($upgraded['pin_salt']);
        Setting::updateOrCreate(['scope' => 'pos'], ['values' => $upgraded]);

        return true;
    }

    /** Riel per US dollar, from Settings → Currencies. */
    public static function usdRate(): float
    {
        return (float) (Currency::where('code', 'USD')->value('rate') ?: 4100);
    }
}
