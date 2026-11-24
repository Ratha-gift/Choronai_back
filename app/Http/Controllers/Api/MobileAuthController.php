<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Bearer-token endpoints for the Expo app. Credential checks, rate limits and
 * audit logging stay in AuthController, so the web cookie flow is unchanged.
 * Responses are camelCase on the wire (ConvertCase), e.g. token_type arrives
 * as tokenType.
 */
class MobileAuthController extends Controller
{
    /** POST /api/v1/mobile/login */
    public function login(Request $request)
    {
        $result = app(AuthController::class)->login($request);

        return response()->json([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => $result['expires_at'],
            'user' => $result['user'],
        ]);
    }

    /** GET /api/v1/mobile/me */
    public function me(Request $request)
    {
        return response()->json($request->user()->toApi());
    }

    /** POST /api/v1/mobile/logout — revokes only the token used for this call. */
    public function logout(Request $request)
    {
        return app(AuthController::class)->logout($request);
    }
}
