<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\Audit;
use App\Support\RequestInfo;
use App\Support\Telegram;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sign-in for the customer app: People → Mobile Accounts keeps the phone
 * number, password and enabled switch; the Expo app sends a bearer token.
 * Staff sign-in (MobileAuthController) is untouched.
 */
class MobileCustomerAuthController extends Controller
{
    /** POST /api/v1/mobile/customer/login */
    public function login(Request $request)
    {
        $data = $request->validate([
            'phone' => 'required|string|max:30',
            'password' => 'required|string',
            'remember' => 'boolean',
        ]);
        $digits = preg_replace('/\D+/', '', $data['phone']);
        if (strlen($digits) < 6) {
            abort(422, 'Enter a valid phone number.');
        }

        $key = 'customer-login:'.$digits.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Telegram::alertOnce('customer-login:'.$key, implode("\n", [
                '🚨 Choronai: មានការសាកចូល app ខុស ៥ ដងក្នុងមួយនាទី',
                'លេខទូរស័ព្ទ: '.$data['phone'],
                ...RequestInfo::lines($request),
                'ចំនួន: '.RateLimiter::attempts($key).' ដង/នាទី',
                'ប្រភេទ: សាកចូលដោយស្វ័យប្រវត្តិ (brute force)',
                'ម៉ោង: '.now()->format('Y-m-d H:i:s'),
                'គណនីនេះត្រូវបានហាមបណ្តោះអាសន្ន ១ នាទី។',
            ]));
            abort(429, 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
        }

        $customer = $this->findByPhone($digits);
        $disabled = $customer && $customer->mobile_password && ! $customer->mobile_enabled;
        if (! $customer || ! $customer->mobile_enabled || ! $customer->mobile_password
            || ! Hash::check($data['password'], $customer->mobile_password)) {
            RateLimiter::hit($key, 60);
            Audit::log('login_failed', 'customer', $customer?->id, null, [
                'ip' => $request->ip(), 'phone' => $data['phone'],
            ]);
            abort($disabled ? 403 : 422, $disabled
                ? 'This account is disabled.'
                : 'Wrong phone number or password.');
        }
        RateLimiter::clear($key);
        Audit::log('login', 'customer', $customer->id, null, [
            'ip' => $request->ip(), 'phone' => $customer->phone,
        ]);

        // Phone sessions are long-lived so the app does not ask every day.
        $days = ($data['remember'] ?? true) ? 30 : 1;
        $expires = now()->addDays($days);
        $token = $customer->createToken('mobile-customer', ['customer'], $expires);
        $customer->forceFill(['mobile_last_login_at' => now()])->saveQuietly();

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expires->toIso8601String(),
            'user' => $this->profile($customer),
        ]);
    }

    /** GET /api/v1/mobile/customer/me */
    public function me(Request $request)
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403, 'This is not a customer account.');
        abort_unless($customer->mobile_enabled, 403, 'This account is disabled.');

        return response()->json($this->profile($customer));
    }

    /**
     * POST /api/v1/mobile/customer/change-password — the phone changes its own
     * password. Other phones are signed out; this device keeps its token.
     */
    public function changePassword(Request $request)
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403, 'This is not a customer account.');
        abort_unless($customer->mobile_enabled, 403, 'This account is disabled.');

        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ]);
        if (! $customer->mobile_password
            || ! Hash::check($data['current_password'], $customer->mobile_password)) {
            abort(422, 'The current password is wrong.');
        }

        // saveQuietly skips the model hook that ends every phone session:
        // the device that changed the password stays signed in, like the web.
        $customer->forceFill(['mobile_password' => $data['password']])->saveQuietly();
        $current = $request->user()->currentAccessToken();
        $customer->tokens()
            ->when($current, fn ($query) => $query->where('id', '!=', $current->id))
            ->delete();

        Audit::log('password_changed', 'customer', $customer->id, null, [
            'ip' => $request->ip(), 'phone' => $customer->phone,
        ]);

        return response()->noContent();
    }

    /** POST /api/v1/mobile/customer/logout — revokes only this device's token. */
    public function logout(Request $request)
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403, 'This is not a customer account.');
        $customer->currentAccessToken()?->delete();
        Audit::log('logout', 'customer', $customer->id, null, [
            'ip' => $request->ip(), 'phone' => $customer->phone,
        ]);

        return response()->noContent();
    }

    /**
     * The app reuses the staff user shape so its screens need no branch logic;
     * points and the member card come from the customer record instead.
     */
    private function profile(Customer $customer): array
    {
        $card = $customer->memberCards()->orderByDesc('created_at')->first();
        $name = (string) $customer->name;

        return [
            'id' => $customer->id,
            'first_name' => $name,
            'last_name' => '',
            'name' => $name,
            'username' => (string) $customer->phone,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'gender' => '',
            'branch' => '',
            'status' => $customer->mobile_enabled ? 'active' : 'inactive',
            'group_id' => '',
            'group' => $card ? 'Member' : 'Customer',
            'permissions' => [],
            'points' => (int) $customer->award_points,
            'is_member' => (bool) $card,
            'card_no' => $card?->card_no,
            'spent' => (int) ($card?->spent ?? 0),
            'member_expiry' => $card?->expiry?->toDateString(),
        ];
    }

    private function findByPhone(string $digits): ?Customer
    {
        $normalized = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), '.', '')";

        return Customer::whereRaw("{$normalized} = ?", [$digits])->first()
            ?? Customer::whereRaw("{$normalized} LIKE ?", ['%'.substr($digits, -8)])->first();
    }
}
