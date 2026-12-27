<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\TerminalRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Last contact of every terminal, for the n8n offline alert. READ ONLY.
 * Returns no employee, punch, fingerprint, token or IP data.
 */
final class DeviceMonitorController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('zkteco.monitor_key', '');
        abort_if(strlen($key) < 32, 404); // Switched off until a long key is configured.
        abort_unless(hash_equals($key, (string) $request->header('X-Monitor-Key', '')), 401);

        $names = $this->optional(fn () => DB::connection('legacy_sqlsrv')->table('dbo.Device')
            ->get(['DeviceSerialNumber', 'DeviceAliasName', 'DeviceName'])
            ->mapWithKeys(fn ($r) => [trim((string) $r->DeviceSerialNumber) => trim((string) ($r->DeviceAliasName ?: $r->DeviceName))])
            ->all());
        $stopped = $this->optional(fn () => TerminalRegistry::ready()
            ? TerminalRegistry::rows()->whereIn('state', ['paused', 'rejected'])->pluck('serial')->all() : []);

        $devices = [];
        foreach (Device::query()->where('status', '!=', Device::STATUS_INACTIVE)
            ->get(['id', 'name', 'serial_number', 'sn', 'status', 'last_seen', 'last_heartbeat']) as $device) {
            $serial = trim((string) $device->serial_number);
            $seen = $device->last_seen ?? $device->last_heartbeat;
            // Same rule as the dashboard: silent for a month means the terminal was replaced.
            if ($serial === '' || ! $seen || $seen->lt(now()->subDays(30)) || in_array($serial, $stopped, true)) {
                continue;
            }
            $devices[] = [
                'serial' => $serial,
                'name' => ($names[$serial] ?? '') ?: ($device->name ?: $serial),
                'last_seen' => $seen->toIso8601String(),
                'minutes_silent' => max(0, intdiv(now()->getTimestamp() - $seen->getTimestamp(), 60)),
            ];
        }

        return response()->json(['checked_at' => now()->toIso8601String(), 'devices' => $devices])
            ->header('Cache-Control', 'no-store');
    }

    /** Names and pauses are extras: without them the last contact is still reported. */
    private function optional(callable $read): array
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            logger()->warning('Device monitor extra unavailable', ['exception' => $e::class]);

            return [];
        }
    }
}
