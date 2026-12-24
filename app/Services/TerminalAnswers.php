<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;

/**
 * Learns once per terminal how it answers about a number that exists and about one that does not.
 * Three read commands, nothing is written. Without this a "no" from the terminal has no meaning.
 */
final class TerminalAnswers
{
    public const PASS = 'fp_http_answers';
    public const FAIL = 'fp_http_answers_failed';
    private const DAYS = 30;
    private const SETTLE = 15;
    private const TIMEOUT = 180;

    public function __construct(private TerminalUserQuestion $question, private TerminalIdentity $identity) {}

    private static function key(Device $device): string
    {
        return 'fp-http-answers:'.$device->id;
    }

    /** ['user' => code, 'nouser' => code, 'empty' => code, 'version' => firmware] or null. */
    public static function result(Device $device): ?array
    {
        $row = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $device->serial_number)
            ->whereIn('event_name', [self::PASS, self::FAIL])->orderByDesc('id')->first(['event_name', 'detail', 'recorded_at']);
        $detail = $row && $row->event_name === self::PASS ? json_decode((string) $row->detail, true) : null;

        return is_array($detail) && strtotime($row->recorded_at.' UTC') > time() - 86400 * self::DAYS
            && ($detail['version'] ?? null) === self::version($device) ? $detail : null;
    }

    /** Why the last attempt gave nothing, while it is recent enough not to repeat it. */
    public static function failure(Device $device): ?string
    {
        $row = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $device->serial_number)
            ->whereIn('event_name', [self::PASS, self::FAIL])->orderByDesc('id')->first(['event_name', 'detail', 'recorded_at']);

        return $row && $row->event_name === self::FAIL && strtotime($row->recorded_at.' UTC') > time() - 3600 ? (string) $row->detail : null;
    }

    /** Firmware from the last time the terminal reported it. */
    private static function version(Device $device): ?string
    {
        $info = array_change_key_case((array) $device->raw_config, CASE_LOWER)['info'] ?? null;

        return is_string($info) ? substr(trim(explode(',', $info)[0]), 0, 60) : null;
    }

    private function finish(Device $device, ?string $failure, array $s): void
    {
        Cache::store('file')->forget(self::key($device));
        TerminalRegistry::audit((string) $device->serial_number, $failure === null ? self::PASS : self::FAIL, $failure
            ?? json_encode(['user' => $s['user'], 'nouser' => $s['nouser'], 'empty' => $s['empty'], 'all' => $s['all'], 'version' => self::version($device)]));
    }

    /** Next read command, or 'OK' while an answer is outstanding. */
    public function poll(Device $device): ?string
    {
        $cache = Cache::store('file');

        return $cache->lock(self::key($device).':lock', 20)->block(5, function () use ($cache, $device) {
            $s = $cache->get(self::key($device)) ?? ['step' => 'user', 'sent' => null, 'tried' => []];
            if ($s['sent'] !== null) {
                $q = $this->question->state($device);
                $done = $s['step'] === 'empty' ? $s['code'] !== null && time() - $s['acked'] >= self::SETTLE
                    : $q && $q['owner'] === $s['owner'] && $q['code'] !== null && ($q['user'] !== null || time() - $q['acked'] >= self::SETTLE);
                if (! $done) {
                    if (time() - $s['sent'] < self::TIMEOUT) {
                        return 'OK';
                    }
                    $this->finish($device, 'no_reply_'.$s['step'], $s);

                    return null;
                }
                if ($s['step'] === 'user') {
                    if ($q['user'] === null) {
                        $s = ['step' => 'user', 'sent' => null, 'tried' => [...$s['tried'], $s['pin']]];
                    } else {
                        $s = ['step' => 'nouser', 'sent' => null, 'tried' => [], 'user' => $q['code'], 'all' => $q['others'] > 0] + $s;
                    }
                } elseif ($s['step'] === 'nouser') {
                    $s = $q['user'] !== null ? ['sent' => null, 'tried' => [...$s['tried'], $s['pin']]] + $s
                        : ['step' => 'empty', 'sent' => null, 'nouser' => $q['code']] + $s;
                } else {
                    $s['empty'] = $s['code'];
                    $this->finish($device, $s['seen'] ? 'fingerprint_for_absent_number' : null, $s);

                    return null;
                }
            }
            $known = array_values(array_unique(array_map(fn ($r) => explode(':', $r['slot'])[0], $this->identity->known($device))));
            $pins = match ($s['step']) {
                'user' => array_slice(array_diff($known, $s['tried']), 0, 50),
                'nouser' => array_diff(array_reverse(OfficeEnrollmentTest::CANDIDATES), $known, $s['tried']),
                default => [$s['pin']],
            };
            if (! $pins || count($s['tried']) >= 5) {
                $this->finish($device, $s['step'] === 'user' ? 'known_users_not_listed' : 'no_unused_test_number', $s);

                return null;
            }
            $run = random_int(1, FingerprintHttpChannel::QUESTIONS - 1);
            $s = ['run' => $run, 'owner' => 'answers:'.$run, 'pin' => (string) ($s['step'] === 'user' ? $pins[array_rand($pins)] : reset($pins)),
                'sent' => time(), 'code' => null, 'acked' => null, 'seen' => false] + $s;
            $cache->put(self::key($device), $s, 3600);

            return 'C:'.FingerprintHttpChannel::probeId($run, $s['step'] === 'empty' ? 'empty' : 'user').':'
                .($s['step'] === 'empty' ? "DATA QUERY FINGERTMP PIN={$s['pin']}\tFID=0" : $this->question->open($device, $s['owner'], $s['pin'], null));
        });
    }

    private function change(Device $device, callable $callback): void
    {
        $cache = Cache::store('file');
        $cache->lock(self::key($device).':lock', 20)->block(5, function () use ($cache, $device, $callback) {
            if ($s = $cache->get(self::key($device))) {
                $callback($s);
                $cache->put(self::key($device), $s, 3600);
            }
        });
    }

    public function acknowledge(Device $device, int $run, string $step, string $code): void
    {
        if ($step === 'user') {
            $this->question->acknowledge($device, 'answers:'.$run, $code);

            return;
        }
        $this->change($device, function (&$s) use ($run, $code) {
            if (($s['run'] ?? null) === $run && $s['code'] === null) {
                [$s['code'], $s['acked']] = [$code, time()];
            }
        });
    }

    public function observe(Device $device, iterable $rows): void
    {
        $s = Cache::store('file')->get(self::key($device));
        if (($s['step'] ?? null) !== 'empty') {
            return;
        }
        foreach ($rows as $row) {
            if ($row['biometric_type'] === 'fingerprint' && (string) $row['employee_code'] === $s['pin']) {
                $this->change($device, function (&$s) { $s['seen'] = true; });
            }
        }
    }
}
