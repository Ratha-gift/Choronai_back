<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit;
use App\Support\RequestInfo;
use App\Support\Settings;
use App\Support\Telegram;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    /**
     * How long a sign-in lasts (System Settings): managers (Owner, or Users ›
     * Edit) default 7 days, staff 8 hours, e.g. one cashier shift. Without
     * "Keep me signed in" it lasts at most 12 hours.
     */
    public static function sessionMinutes(User $user, bool $remember): int
    {
        $manager = $user->group?->is_owner || $user->hasPermission('users.edit');
        $hours = (float) ($manager
            ? Settings::get('system', 'admin_session_hours', 168)
            : Settings::get('system', 'staff_session_hours', 8));
        // Settings are editable, so one bad value must not mint year-long tokens.
        $hours = min(720, max(0.25, $hours ?: ($manager ? 168 : 8)));

        return (int) round(60 * ($remember ? $hours : min($hours, 12)));
    }

    /** The visitor's address for the sign-in history; a public peer is never trusted to name itself. */
    private static function forwardedIp(Request $request): string
    {
        $peer = (string) $request->ip();
        $forwarded = $request->header('X-Client-IP');
        $privatePeer = $peer !== ''
            && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;

        return $privatePeer && $forwarded ? $forwarded : $peer;
    }

    /** Returns a bearer token; POS computers keep it for offline sync too. */
    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
            'remember' => 'boolean',
        ]);
        // Limit by the address that really reached us: X-Client-IP comes from
        // the caller (the mobile app can send anything), so it must not decide
        // whether the attempt limit applies. Laravel sees the frontend proxy.
        $key = 'login:'.mb_strtolower($data['username']).'|'.$request->ip();
        // X-Client-IP is only shown in the history, and only when the request
        // came from a private network (the Next.js proxy in Docker).
        $ip = self::forwardedIp($request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Telegram::alertOnce('login-user:'.$key, implode("\n", [
                '🚨 Choronai: មានការសាកចូលខុស ៥ ដងក្នុងមួយនាទី',
                'គណនី: '.$data['username'],
                ...RequestInfo::lines($request),
                'ចំនួន: '.RateLimiter::attempts($key).' ដង/នាទី',
                'ប្រភេទ: សាកចូលដោយស្វ័យប្រវត្តិ (brute force)',
                'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
                'គណនីនេះត្រូវបានហាមបណ្តោះអាសន្ន ១ នាទី។',
            ]));
            abort(429, 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
        }

        // Username, or the email address browsers often fill in.
        $login = mb_strtolower(trim($data['username']));
        $user = User::whereRaw('LOWER(username) = ?', [$login])->first()
            ?? (str_contains($login, '@') ? User::whereRaw('LOWER(email) = ?', [$login])->first() : null);
        // Users imported from the old frontend: check its SHA-256 hash once,
        // then store the password the normal way (bcrypt).
        if ($user && $user->legacy_password_hash && hash_equals(
            $user->legacy_password_hash,
            hash('sha256', 'choronai:'.mb_strtolower($user->username).':'.$data['password']),
        )) {
            $user->update(['password' => $data['password'], 'legacy_password_hash' => null]);
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            Audit::log('login_failed', 'user', $user?->id, null, ['ip' => $ip, 'username' => $data['username']]);
            abort(422, 'Wrong username or password.');
        }
        if ($user->status === 'inactive') {
            Audit::log('login_failed', 'user', $user->id, null, ['ip' => $ip, 'username' => $user->username, 'reason' => 'inactive']);
            abort(403, 'This account is inactive.');
        }
        RateLimiter::clear($key);
        // Sign-in history (Server Status → Sign-in history).
        Audit::log('login', 'user', $user->id, null, ['ip' => $ip, 'username' => $user->username]);

        $expires = now()->addMinutes(self::sessionMinutes($user, (bool) ($data['remember'] ?? false)));
        $token = $user->createToken('web', ['*'], $expires);

        return [
            'token' => $token->plainTextToken,
            'expires_at' => $expires->toIso8601String(),
            'user' => $user->toApi(),
        ];
    }

    public function me(Request $request)
    {
        return $request->user()->toApi();
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        Audit::log('logout', 'user', $request->user()->id, null, [
            'ip' => self::forwardedIp($request), 'username' => $request->user()->username,
        ]);

        return response()->noContent();
    }

    /** GET /audit/logins: the latest sign-ins, failed sign-ins and sign-outs. */
    public function loginHistory(Request $request)
    {
        $limit = min(500, max(1, (int) $request->query('limit', 100)));

        return AuditLog::whereIn('action', ['login', 'login_failed', 'logout'])
            ->latest('created_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'at' => $row->created_at,
                'action' => $row->action,
                'username' => $row->after['username'] ?? null,
                'ip' => $row->after['ip'] ?? null,
                'reason' => $row->after['reason'] ?? null,
            ]);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            abort(422, 'The current password is wrong.');
        }
        $user->update(['password' => $data['password']]);
        // Sign out every other device.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->noContent();
    }
}
