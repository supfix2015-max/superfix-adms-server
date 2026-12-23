<?php

namespace App\Services;

use App\Models\Device;
use App\Models\EmployeeBiometric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Read-only capability check for one terminal. This class can only emit DATA QUERY.
 *
 *   read:   a slot known to be full must come back unchanged
 *   roster: the user list must match the count the terminal reports
 *   empty:  records how the terminal answers for a number proven absent
 *
 * Delivery stays locked for a serial until this has passed on its current firmware.
 */
final class FingerprintHttpProbe
{
    public const PASS = 'fp_http_probe_pass';
    public const FAIL = 'fp_http_probe_fail';
    private const VALID_DAYS = 30;
    private const TIMEOUT = 300;

    public function __construct(private FingerprintHttpChannel $channel, private TerminalRoster $roster) {}

    private static function key(Device $device): string
    {
        return 'fp-http-probe:'.$device->id;
    }

    public static function state(Device $device): ?array
    {
        return Cache::store('file')->get(self::key($device));
    }

    private function change(Device $device, callable $callback): mixed
    {
        $cache = Cache::store('file');
        $key = self::key($device);

        return $cache->lock($key.':lock', 20)->block(5, function () use ($cache, $key, $callback) {
            $state = $cache->get($key);
            $before = $state;
            $result = $callback($state);
            if ($state !== $before) {
                $state === null ? $cache->forget($key) : $cache->put($key, $state, 3600);
            }

            return $result;
        });
    }

    /** Newest result for this serial, or null. A failure cancels an earlier pass. */
    public static function result(string $serial, ?string $version = null): ?array
    {
        $row = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $serial)
            ->whereIn('event_name', [self::PASS, self::FAIL])->orderByDesc('id')->first(['event_name', 'detail', 'recorded_at']);
        $detail = $row && $row->event_name === self::PASS ? json_decode((string) $row->detail, true) : null;
        if (! is_array($detail) || strtotime($row->recorded_at.' UTC') < time() - 86400 * self::VALID_DAYS
            || ($version !== null && ($detail['version'] ?? null) !== $version)) {
            return null;
        }

        return $detail;
    }

    public function start(int $biometric, int $actor): void
    {
        $row = EmployeeBiometric::query()->find($biometric);
        $device = $row ? Device::query()->find($row->device_id) : null;
        $reason = match (true) {
            $actor < 1 => 'An operator is required.',
            ! $device || ! FingerprintHttpChannel::listed((string) $device->serial_number) => 'Choose a fingerprint stored from a terminal listed for HTTP.',
            $row->biometric_type !== 'fingerprint' || $row->is_valid === false || ! preg_match('/^\d{1,32}$/D', (string) $row->employee_code)
                || ! preg_match('/^[0-9]$/D', (string) $row->template_index) || ! $row->template_data => 'This record cannot be used for a read check.',
            TerminalRegistry::db()->table(FingerprintReviewService::TABLE)->where('target_device_id', $device->id)
                ->whereIn('state', ['sent_user', 'sent_fp'])->exists() => 'A delivery is open on this terminal.',
            default => null,
        };
        if ($reason) {
            throw ValidationException::withMessages(['fp_http' => $reason]);
        }
        $this->change($device, function (&$s) use ($row, $actor) {
            if ($s) {
                throw ValidationException::withMessages(['fp_http' => 'A read check is already running.']);
            }
            $s = ['run' => random_int(1, 1200000), 'step' => 'read', 'sent' => null, 'ack' => null, 'acked' => null, 'match' => null,
                'biometric' => (int) $row->id, 'pin' => (string) $row->employee_code, 'fid' => (string) $row->template_index,
                'hash' => strtoupper(hash('sha256', (string) $row->template_data)), 'actor' => $actor, 'created' => time()];
        });
    }

    private function finish(Device $device, ?array &$s, ?string $failure, array $detail = []): void
    {
        TerminalRegistry::audit((string) $device->serial_number, $failure === null ? self::PASS : self::FAIL,
            json_encode($failure === null ? $detail : ['reason' => $failure, 'step' => $s['step']], JSON_THROW_ON_ERROR), $s['actor']);
        $s = null;
    }

    /** Next read command, 'OK' while an answer is outstanding, null when no check is running. */
    public function poll(Request $request, Device $device): ?string
    {
        if (! self::state($device)) {
            return null;
        }
        if ($reason = $this->channel->denial($request, $device)) {
            FingerprintHttpChannel::note($device, $reason);

            return null;
        }
        $counts = FingerprintHttpChannel::counts($request);
        $ip = FingerprintHttpChannel::sourceIp($request);

        return $this->change($device, function (&$s) use ($device, $counts, $ip) {
            if (! $s) {
                return null;
            }
            if (time() - $s['created'] >= 2700) {
                $this->finish($device, $s, 'time_limit');

                return null;
            }
            $id = FingerprintHttpChannel::probeId($s['run'], $s['step']);
            if ($s['sent'] === null) {
                if ($s['step'] === 'roster') {
                    if ($counts === null || ! $this->roster->available($device)) {
                        FingerprintHttpChannel::note($device, $counts === null ? 'counts_not_reported' : 'roster_cooldown');

                        return null;
                    }
                    $this->roster->start($device, 'probe:'.$s['run'], $ip, $counts, array_fill_keys(OfficeEnrollmentTest::CANDIDATES, null));
                }
                $s['sent'] = time();
                $s['ack'] = $s['acked'] = $s['match'] = null;

                return "C:$id:".($s['step'] === 'roster' ? 'DATA QUERY USERINFO' : "DATA QUERY FINGERTMP PIN={$s['pin']}\tFID={$s['fid']}");
            }
            if ($s['step'] === 'roster') {
                $verdict = $this->roster->verdict($device, 'probe:'.$s['run'], $counts, $ip);
                if ($verdict === 'waiting') {
                    return 'OK';
                }
                $roster = $this->roster->state($device);
                $free = $verdict === 'proved' ? array_values(array_filter(OfficeEnrollmentTest::CANDIDATES, fn ($pin) => $this->roster->user($roster, $pin) === null)) : [];
                if (! $free) {
                    $this->finish($device, $s, $verdict === 'proved' ? 'no_unused_test_number' : $verdict);

                    return null;
                }
                $s = ['step' => 'empty', 'sent' => null, 'pin' => $free[0], 'users' => $roster['users'], 'version' => $counts['version'] ?? null] + $s;

                return null;
            }
            if ($s['match'] === 'differs' || ($s['step'] === 'empty' && $s['match'] !== null)) {
                $this->finish($device, $s, $s['step'] === 'empty' ? 'template_for_absent_user' : 'read_not_stable');

                return null;
            }
            if ($s['step'] === 'read' && $s['ack'] !== null && ($s['ack'] !== '0' || $s['match'] !== null)) {
                if ($s['ack'] !== '0') {
                    $this->finish($device, $s, 'read_return_'.$s['ack']);

                    return null;
                }
                $s = ['step' => 'roster', 'sent' => null, 'read' => $s['match']] + $s;

                return null;
            }
            if ($s['step'] === 'empty' && $s['ack'] !== null && time() - $s['acked'] >= 30) {
                $this->finish($device, $s, null, ['read' => $s['read'], 'users' => $s['users'], 'empty' => $s['ack'], 'version' => $s['version']]);

                return null;
            }
            if (time() - $s['sent'] >= self::TIMEOUT) {
                // Not "unsupported" and not "empty": only that the check could not be completed.
                $this->finish($device, $s, ($s['ack'] === null ? 'no_reply_' : 'no_template_received_').$s['step']);

                return null;
            }

            return 'OK';
        });
    }

    public function acknowledge(Request $request, Device $device, int $run, string|false $step, string $code): void
    {
        if ($this->channel->denial($request, $device) !== null || ! preg_match('/^-?\d{1,9}$/D', $code)) {
            return;
        }
        $this->change($device, function (&$s) use ($device, $run, $step, $code) {
            if (! $s || $s['run'] !== $run || $s['step'] !== $step || $s['sent'] === null || $s['ack'] !== null) {
                return;
            }
            $s['ack'] = $code;
            $s['acked'] = time();
            if ($step === 'roster') {
                $this->roster->acknowledge($device, 'probe:'.$run, $code);
            }
        });
    }

    public function observe(Device $device, iterable $rows): void
    {
        if (! self::state($device)) {
            return;
        }
        $this->change($device, function (&$s) use ($rows) {
            if (! $s || $s['sent'] === null || $s['step'] === 'roster') {
                return;
            }
            foreach ($rows as $row) {
                if ($row['biometric_type'] === 'fingerprint' && (string) $row['employee_code'] === $s['pin'] && (string) $row['template_index'] === $s['fid']) {
                    $s['match'] = $s['step'] === 'empty' ? 'differs' : FingerprintHttpChannel::compare((string) $row['template_data'], $s['hash'], '');
                }
            }
        });
    }
}
