<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one Settings → Mobile App message to every registered phone. Runs
 * on the queue because Expo accepts 100 messages per request, and the
 * dashboard should not wait for a shop with many customers.
 */
class SendPushBroadcast implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 180;

    public function __construct(public string $broadcastId) {}

    public function handle(): void
    {
        $broadcast = PushBroadcast::find($this->broadcastId);
        if (! $broadcast) {
            return;
        }

        $broadcast->forceFill(['status' => 'sending'])->save();

        $sent = 0;
        $failed = 0;
        $invalid = [];

        try {
            // id ties break equal created_at values so chunk offsets never
            // skip or repeat a phone.
            DeviceToken::query()->orderBy('created_at')->orderBy('id')->chunk(100, function ($tokens) use ($broadcast, &$sent, &$failed, &$invalid) {
                $rows = array_values($tokens->all());
                $messages = array_map(fn (DeviceToken $row) => [
                    'to' => $row->token,
                    'title' => $broadcast->title,
                    'body' => $broadcast->body,
                    'sound' => 'default',
                    'priority' => 'high',
                    'channelId' => 'default',
                    'data' => ['type' => 'broadcast', 'broadcastId' => $broadcast->id],
                ], $rows);

                $response = Http::timeout(20)
                    ->acceptJson()
                    ->post('https://exp.host/--/api/v2/push/send', $messages);

                $tickets = $response->json('data');
                if (! $response->successful() || ! is_array($tickets)) {
                    $failed += count($rows);

                    return;
                }

                foreach ($rows as $index => $row) {
                    $ticket = $tickets[$index] ?? [];
                    if (($ticket['status'] ?? '') === 'ok') {
                        $sent++;
                        continue;
                    }
                    $failed++;
                    // Apple/Google say this phone no longer accepts push;
                    // keeping the token would fail on every future send.
                    if (($ticket['details']['error'] ?? '') === 'DeviceNotRegistered') {
                        $invalid[] = $row->token;
                    }
                }
            });

            if ($invalid) {
                DeviceToken::whereIn('token', $invalid)->delete();
            }

            $broadcast->forceFill([
                'status' => 'sent',
                'sent_count' => $sent,
                'failed_count' => $failed,
                'error' => null,
            ])->save();
        } catch (Throwable $error) {
            $broadcast->forceFill([
                'status' => 'failed',
                'sent_count' => $sent,
                'failed_count' => $failed,
                'error' => substr($error->getMessage(), 0, 500),
            ])->save();
        }
    }
}
