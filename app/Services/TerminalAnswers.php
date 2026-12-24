<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;

/**
 * Learns once per terminal how it answers about a number that exists and about one that does not.
 * Four read commands, nothing is written. Without this a "no" from the terminal has no meaning.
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

    /**
     * Reply codes for: a user who is there, one who is not, a finger of somebody who is not there, and a finger that
     * somebody who is there does not have. Null until learned.
     */
    public static function result(Device $device): ?array
    {
        $row = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $device->serial_number)
            ->whereIn('event_name', [self::PASS, self::FAIL])->orderByDesc('id')->first(['event_name', 'detail', 'recorded_at']);
        $detail = $row && $row->event_name === self::PASS ? json_decode((string) $row->detail, true) : null;

        return is_array($detail) && array_key_exists('slot', $detail) && strtotime($row->recorded_at.' UTC') > time() - 86400 * self::DAYS
            && ($detail['version'] ?? null) === self::version($device) ? $detail : null;
    }

    /** Why the last attempt gave nothing, while it is recent enough not to repeat it. */
    public static function failure(Device $device): ?string
    {
        $row = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $device->serial_number)
            ->whereIn('event_name', [self::PASS, self::FAIL])->orderByDesc('id')->first(['event_name', 'detail', 'recorded_at']);

        return $row && $row->event_name === self::FAIL && strtotime($row->recorded_at.' UTC') > time() - (str_starts_with((string) $row->detail, 'no_reply') ? 600 : 3600) ? (string) $row->detail : null;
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
            ?? json_encode(['user' => $s['user'], 'nouser' => $s['nouser'], 'empty' => $s['empty'], 'slot' => $s['slot'], 'all' => $s['all'], 'version' => self::version($device)]));
    }

    /** Next read command, or 'OK' while an answer is outstanding. */
    public function poll(Device $device): ?string
    {
        $cache = Cache::store('file');

        return $cache->lock(self::key($device).':lock', 20)->block(5, function () use ($cache, $device) {
            $s = $cache->get(self::key($device)) ?? ['step' => 'user', 'sent' => null, 'tried' => []];
            if ($s['sent'] !== null) {
                $q = $this->question->state($device);
                $done = in_array($s['step'], ['empty', 'slot'], true) ? $s['code'] !== null && time() - $s['acked'] >= self::SETTLE
                    : $q && $q['owner'] === $s['owner'] && $q['code'] !== null && ($q['user'] !== null || time() - $q['acked'] >= self::SETTLE);
                if (! $done) {
                    if (time() - $s['sent'] < self::TIMEOUT) {
                        return 'OK';
                    }
                    // A lost message says nothing about the terminal: the same step is asked again.
                    $s['lost'] = ($s['lost'] ?? 0) + 1;
                    if ($s['lost'] > 4) {
                        $this->finish($device, 'no_reply_'.$s['step'], $s);

                        return null;
                    }
                } elseif ($s['step'] === 'user') {
                    if ($q['user'] === null) {
                        $s = ['step' => 'user', 'sent' => null, 'tried' => [...$s['tried'], $s['pin']]] + $s;
                    } else {
                        $s = ['step' => 'nouser', 'sent' => null, 'tried' => [], 'person' => $s['pin'], 'user' => $q['code'], 'all' => $q['others'] > 0] + $s;
                    }
                } elseif ($s['step'] === 'nouser') {
                    $s = $q['user'] !== null ? ['sent' => null, 'tried' => [...$s['tried'], $s['pin']]] + $s
                        : ['step' => 'empty', 'sent' => null, 'nouser' => $q['code']] + $s;
                } elseif ($s['step'] === 'empty') {
                    if ($s['seen']) {
                        $this->finish($device, 'fingerprint_for_absent_number', $s);

                        return null;
                    }
                    $s = ['step' => 'slot', 'sent' => null, 'tried' => [], 'empty' => $s['code']] + $s;
                } elseif ($s['seen']) {
                    $s = ['sent' => null, 'tried' => [...$s['tried'], $s['fid']]] + $s;
                } else {
                    $s['slot'] = $s['code'];
                    $this->finish($device, null, $s);

                    return null;
                }
            }
            $slots = array_column($this->identity->known($device), 'slot');
            $known = array_values(array_unique(array_map(fn ($v) => explode(':', $v)[0], $slots)));
            $pins = match ($s['step']) {
                'user' => array_slice(array_diff($known, $s['tried']), 0, 50),
                'nouser' => array_diff(array_reverse(OfficeEnrollmentTest::CANDIDATES), $known, $s['tried']),
                // A finger the server has never seen for this person. If it is there after all, the next one is tried.
                'slot' => array_filter([1, 8, 2, 9, 3, 0, 4, 5], fn ($fid) => ! in_array($s['person'].':'.$fid, $slots, true) && ! in_array($fid, $s['tried'], true)),
                default => [$s['pin']],
            };
            if (! $pins || count($s['tried']) >= 5) {
                $this->finish($device, ['user' => 'known_users_not_listed', 'slot' => 'no_free_finger_found'][$s['step']] ?? 'no_unused_test_number', $s);

                return null;
            }
            $run = random_int(1, FingerprintHttpChannel::QUESTIONS - 1);
            $s = ['run' => $run, 'owner' => 'answers:'.$run, 'fid' => $s['step'] === 'slot' ? reset($pins) : 0,
                'pin' => (string) match ($s['step']) { 'user' => $pins[array_rand($pins)], 'slot' => $s['person'], default => reset($pins) },
                'sent' => time(), 'code' => null, 'acked' => null, 'seen' => false] + $s;
            $cache->put(self::key($device), $s, 3600);

            return 'C:'.FingerprintHttpChannel::probeId($run, in_array($s['step'], ['empty', 'slot'], true) ? 'empty' : 'user').':'
                .(in_array($s['step'], ['empty', 'slot'], true) ? "DATA QUERY FINGERTMP PIN={$s['pin']}\tFID={$s['fid']}" : $this->question->open($device, $s['owner'], $s['pin'], null));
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
        if (! in_array($s['step'] ?? null, ['empty', 'slot'], true)) {
            return;
        }
        foreach ($rows as $row) {
            if ($row['biometric_type'] === 'fingerprint' && (string) $row['employee_code'] === $s['pin'] && ($s['step'] === 'empty' || (string) $row['template_index'] === (string) $s['fid'])) {
                $this->change($device, function (&$s) { $s['seen'] = true; });
            }
        }
    }
}
