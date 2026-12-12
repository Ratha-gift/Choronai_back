<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ScaleDevice;
use App\Models\ScaleJob;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Label scales (Rongta RLS1000/1100 ...). Settings → Scale manages the
 * devices; a small bridge at the branch pulls scale_jobs over HTTPS with the
 * token it got from a pairing code, and applies them to the scale on the
 * branch LAN. The browser can never reach that LAN itself.
 */
class ScaleController extends Controller
{
    /** Devices, as Settings → Scale shows them. */
    public function index()
    {
        return ['rows' => ScaleDevice::orderBy('name')->get()->map(fn (ScaleDevice $device) => $this->present($device))];
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $device = ScaleDevice::create($data);
        Audit::log('create', 'scale_device', $device->id, null, $data);

        return response()->json($this->present($device), 201);
    }

    public function update(Request $request, ScaleDevice $device)
    {
        $data = $request->validate($this->rules());
        $device->update($data);
        Audit::log('update', 'scale_device', $device->id, null, $data);

        return $this->present($device->refresh());
    }

    public function destroy(ScaleDevice $device)
    {
        $device->delete();
        Audit::log('delete', 'scale_device', $device->id, ['name' => $device->name], null);

        return response()->noContent();
    }

    /** A 6-digit code the bridge trades for a token; it expires in 15 minutes. */
    public function pair(ScaleDevice $device)
    {
        abort_unless($device->enabled, 422, 'Enable the device first.');
        $code = $this->pairingCode();
        $device->update([
            'pairing_code' => $code,
            'pairing_expires_at' => now()->addMinutes(15),
        ]);
        Audit::log('update', 'scale_device', $device->id, null, ['pairing' => 'code issued']);

        return $this->present($device->refresh());
    }

    /** Sends every product with a PLU to the device (replaces its pending list). */
    public function queue(Request $request)
    {
        $data = $request->validate([
            'device_ids' => ['required', 'array', 'min:1'],
            'device_ids.*' => ['uuid', 'exists:scale_devices,id'],
        ]);
        $items = Product::query()
            ->whereNotNull('plu_code')->where('plu_code', '!=', '')
            ->orderBy('name')
            ->limit(10000)
            ->get(['plu_code', 'name', 'price', 'unit', 'sale_unit', 'sku'])
            ->map(fn (Product $product) => [
                'plu' => (int) $product->plu_code,
                'name' => $product->name,
                'price' => (int) $product->price,
                'unit' => $product->sale_unit ?: $product->unit,
                'sku' => $product->sku,
            ])->values()->all();

        $queued = DB::transaction(function () use ($data, $items) {
            $devices = ScaleDevice::whereIn('id', $data['device_ids'])->get();
            foreach ($devices as $device) {
                // A newer list replaces one the scale has not applied yet.
                $device->jobs()->where('kind', 'plu')->whereIn('status', ['pending', 'sent'])->delete();
                ScaleJob::create([
                    'device_id' => $device->id,
                    'kind' => 'plu',
                    'payload' => ['items' => $items],
                ]);
            }

            return $devices->count();
        });

        return ['queued' => $queued, 'items' => count($items)];
    }

    /** The barcode rule the POS uses for weight labels (also shown in Settings). */
    public function rule()
    {
        $scale = Settings::all('scale');

        return [
            'scaleEnabled' => (bool) ($scale['scale_enabled'] ?? false),
            'barcodePrefix' => (string) ($scale['barcode_prefix'] ?? '22'),
            'pluDigits' => (int) ($scale['plu_digits'] ?? 6),
            'weightDigits' => (int) ($scale['weight_digits'] ?? 5),
            'weightDecimals' => (int) ($scale['weight_decimals'] ?? 3),
        ];
    }

    // ---- Bridge (no user session; bearer token from pairing) ----

    /** Trades a pairing code for the device's token. Only the hash is stored. */
    public function bridgePair(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6'], 'bridge' => ['nullable', 'string', 'max:120']]);
        $device = ScaleDevice::where('pairing_code', $data['code'])
            ->where('enabled', true)
            ->where('pairing_expires_at', '>', now())
            ->first();
        abort_unless($device, 422, 'That code is wrong or has expired.');

        $token = Str::random(48);
        $device->update([
            'token_hash' => hash('sha256', $token),
            'pairing_code' => null,
            'pairing_expires_at' => null,
            'last_seen_at' => now(),
            'last_error' => $data['bridge'] ?? null,
        ]);
        Audit::log('update', 'scale_device', $device->id, null, ['pairing' => 'bridge paired']);

        return [
            'token' => $token,
            'device' => $this->bridgeConfig($device->refresh()),
            'rule' => $this->rule(),
        ];
    }

    /** Pending jobs; a job that was sent but never acknowledged is retried. */
    public function bridgeJobs(Request $request)
    {
        $device = $this->bridgeDevice($request);
        $jobs = ScaleJob::where('device_id', $device->id)
            ->where(fn ($query) => $query->where('status', 'pending')
                ->orWhere(fn ($sent) => $sent->where('status', 'sent')->where('sent_at', '<', now()->subMinutes(5))))
            ->orderBy('created_at')
            ->limit(10)
            ->get();
        foreach ($jobs as $job) {
            $job->update(['status' => 'sent', 'sent_at' => now()]);
            $job->increment('attempts');
        }

        return [
            'jobs' => $jobs->map(fn (ScaleJob $job) => [
                'id' => $job->id,
                'kind' => $job->kind,
                'payload' => $job->payload,
            ]),
            'device' => $this->bridgeConfig($device),
        ];
    }

    public function bridgeAck(Request $request, ScaleJob $job)
    {
        $device = $this->bridgeDevice($request);
        abort_unless($job->device_id === $device->id, 404);
        $data = $request->validate([
            'status' => ['required', 'in:done,failed'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);
        $job->update([
            'status' => $data['status'],
            'error' => $data['error'] ?? null,
            'done_at' => now(),
        ]);

        return ['ok' => true];
    }

    public function bridgeHeartbeat(Request $request)
    {
        $device = $this->bridgeDevice($request);
        $data = $request->validate(['error' => ['nullable', 'string', 'max:500']]);
        $device->update(['last_seen_at' => now(), 'last_error' => $data['error'] ?? null]);

        return ['ok' => true, 'device' => $this->bridgeConfig($device)];
    }

    private function bridgeDevice(Request $request): ScaleDevice
    {
        $token = (string) $request->bearerToken();
        abort_if($token === '', 401, 'Pair the bridge first.');
        $device = ScaleDevice::where('token_hash', hash('sha256', $token))
            ->where('enabled', true)
            ->first();
        abort_unless($device, 401, 'Unknown or disabled device.');

        return $device;
    }

    private function pairingCode(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = (string) random_int(100000, 999999);
            if (! ScaleDevice::where('pairing_code', $code)->where('pairing_expires_at', '>', now())->exists()) {
                return $code;
            }
        }

        return (string) random_int(100000, 999999);
    }

    private function present(ScaleDevice $device): array
    {
        $pairing = $device->pairing_expires_at?->isFuture();

        return [
            'id' => $device->id,
            'name' => $device->name,
            'branch' => $device->branch,
            'protocol' => $device->protocol,
            'host' => $device->host,
            'port' => $device->port,
            'comPort' => $device->com_port,
            'baud' => $device->baud,
            'enabled' => $device->enabled,
            'paired' => $device->token_hash !== null,
            'pairingCode' => $pairing ? $device->pairing_code : null,
            'pairingExpiresAt' => $pairing ? $device->pairing_expires_at?->toIso8601String() : null,
            'lastSeenAt' => $device->last_seen_at?->toIso8601String(),
            'lastError' => $device->last_error,
            'createdAt' => $device->created_at?->toIso8601String(),
        ];
    }

    private function bridgeConfig(ScaleDevice $device): array
    {
        return [
            'id' => $device->id,
            'name' => $device->name,
            'protocol' => $device->protocol,
            'host' => $device->host,
            'port' => $device->port,
            'comPort' => $device->com_port,
            'baud' => $device->baud,
        ];
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'protocol' => ['required', 'in:tcp,rs232'],
            'host' => ['nullable', 'string', 'max:200'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'com_port' => ['nullable', 'string', 'max:20'],
            'baud' => ['nullable', 'integer', 'min:300', 'max:115200'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}