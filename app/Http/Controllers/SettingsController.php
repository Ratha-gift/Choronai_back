<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Images;
use App\Support\Settings;
use Illuminate\Http\Request;
use App\Services\FrontendWorkspace;

class SettingsController extends Controller
{
    private const SCOPES = ['system', 'pos', 'mobile', 'scale'];

    public function show(string $scope)
    {
        abort_unless(in_array($scope, self::SCOPES, true), 404);

        return Settings::public($scope);
    }

    /** Saves only the keys sent; others keep their value. */
    public function update(Request $request, string $scope)
    {
        abort_unless(in_array($scope, self::SCOPES, true), 404);
        // The scale settings live with the POS permission; everything else
        // needs its own settings.* permission (or settings.edit).
        $allowed = $scope === 'scale'
            ? $request->user()->hasPermission('settings.pos') || $request->user()->hasPermission('settings.edit')
            : $request->user()->hasPermission("settings.{$scope}") || $request->user()->hasPermission('settings.edit');
        abort_unless($allowed, 403);
        $values = collect($request->all())
            ->except(['has_pin', 'pin_hash', 'pin_salt'])
            ->filter(fn ($value) => is_scalar($value) || $value === null || is_array($value))
            ->all();
        if ($scope === 'mobile') {
            $values = collect($values)->only(array_keys(Settings::DEFAULTS['mobile']))->all();
            if (array_key_exists('banners', $values)) {
                $values['banners'] = collect(is_array($values['banners']) ? $values['banners'] : [])
                    ->filter(fn ($banner) => is_array($banner))
                    ->take(20)
                    ->map(fn ($banner) => collect($banner)->only([
                        'id', 'title', 'subtitle', 'image', 'action', 'target', 'active', 'start', 'end',
                    ])->all())
                    ->values()->all();
            }
        }
        // A saved value must not unlock year-long tokens (see AuthController).
        foreach (['admin_session_hours', 'staff_session_hours'] as $hoursKey) {
            if (isset($values[$hoursKey]) && is_numeric($values[$hoursKey])) {
                $values[$hoursKey] = min(720, max(0.25, (float) $values[$hoursKey]));
            }
        }
        Audit::log('update', "settings.{$scope}", null, null, $this->auditValues(collect($values)->except('pin_code')->all()));
        $saved = Settings::put($scope, $values);
        if ($scope !== 'mobile') {
            $changes = [
                ['collection' => 'choronai-'.$scope.'-settings-v1', 'row_id' => null, 'op' => 'full'],
            ];
            if ($scope === 'system' && array_key_exists('logo', $values)) {
                $changes[] = ['collection' => 'choronai-logo-v1', 'row_id' => null, 'op' => 'full'];
            }
            $request->attributes->set('workspace_changes', $changes);
        }

        return $saved;
    }

    /** Keeps inline image data URLs out of audit_logs; values stay in settings. */
    private function auditValues(array $values, int $depth = 0): array
    {
        if ($depth >= 5) {
            return [];
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->auditValues($value, $depth + 1);
            } elseif (is_string($value)) {
                if (str_starts_with($value, 'data:')) {
                    $values[$key] = '[image]';
                } elseif (strlen($value) > 1000) {
                    $values[$key] = mb_substr($value, 0, 1000, 'UTF-8').'…';
                }
            }
        }

        return $values;
    }

    public function logo(Request $request)
    {
        abort_unless($request->user()->hasPermission('settings.system') || $request->user()->hasPermission('settings.edit'), 403);
        $request->validate(['logo' => 'required|image|max:2048']);
        // The logo goes to R2 (business-images/) when it is configured.
        $path = Images::store($request->file('logo'), 'business-images');
        Settings::put('system', ['logo' => Images::url($path)]);
        $request->attributes->set('workspace_changes', [
            ['collection' => 'choronai-system-settings-v1', 'row_id' => null, 'op' => 'full'],
            ['collection' => 'choronai-logo-v1', 'row_id' => null, 'op' => 'full'],
        ]);

        return ['path' => $path, 'url' => Images::url($path)];
    }
}
