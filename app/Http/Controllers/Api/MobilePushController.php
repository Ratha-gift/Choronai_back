<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushBroadcast;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Support\Audit;
use Illuminate\Http\Request;

/**
 * Push notifications for the app. The phone registers its Expo token after
 * sign-in; Settings → Mobile App broadcasts a message to every registered
 * phone. Seen in the store build only: Expo Go cannot receive remote push.
 */
class MobilePushController extends Controller
{
    /** POST /api/v1/mobile/device-token and /mobile/customer/device-token */
    public function registerToken(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:255',
            'platform' => 'nullable|in:ios,android,unknown',
        ]);

        // Same phone signing in as another account replaces the ownership.
        DeviceToken::updateOrCreate(['token' => $data['token']], [
            'owner_type' => $request->user()->getMorphClass(),
            'owner_id' => $request->user()->getKey(),
            'platform' => $data['platform'] ?? 'unknown',
            'last_seen_at' => now(),
        ]);

        return response()->noContent();
    }

    /** DELETE with {token}. Only the signed-in owner can remove a token. */
    public function unregisterToken(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:255',
        ]);

        DeviceToken::where('token', $data['token'])
            ->where('owner_type', $request->user()->getMorphClass())
            ->where('owner_id', $request->user()->getKey())
            ->delete();

        return response()->noContent();
    }

    /** POST /api/v1/mobile/broadcast — staff with Settings → Mobile App. */
    public function broadcast(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:80',
            'body' => 'required|string|max:500',
        ]);

        $broadcast = PushBroadcast::create([
            'title' => $data['title'],
            'body' => $data['body'],
            'status' => 'queued',
            'created_by' => $request->user()->getKey(),
        ]);

        SendPushBroadcast::dispatch($broadcast->id);
        Audit::log('push_broadcast', 'mobile', $broadcast->id, null, [
            'title' => $broadcast->title,
        ]);

        return response()->json($broadcast, 202);
    }

    /** GET /api/v1/mobile/broadcasts — reachable phones and recent sends. */
    public function broadcasts()
    {
        return response()->json([
            'tokenCount' => DeviceToken::count(),
            'items' => PushBroadcast::latest()->limit(10)->get(),
        ]);
    }
}
