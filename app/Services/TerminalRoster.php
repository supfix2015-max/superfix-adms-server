<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Proves who is, and who is not, registered on a terminal.
 *
 * Absence is accepted only when the terminal reported N users before and after the
 * read and exactly N different users arrived. A quiet period, an acknowledgement or
 * a missing answer proves nothing and leaves the result open.
 *
 * Numbers are kept as keyed digests; names, passwords and cards are never stored.
 */
final class TerminalRoster
{
    private const KEEP = 1800;
    private const LIMIT = 600;
    private const QUIET = 20;
    /** Lets batches that belong to an earlier read arrive before a new one starts. */
    private const COOLDOWN = 300;

    private function cache()
    {
        return Cache::store('file');
    }

    private static function key(int $device): string
    {
        return 'fp-http-roster:'.$device;
    }

    public static function digest(string $pin): string
    {
        // 007 and 7 are treated as one number: the cautious reading for an absence check.
        $pin = trim($pin);

        return hash_hmac('sha256', ltrim($pin, '0') === '' ? '0' : ltrim($pin, '0'), (string) config('app.key'));
    }

    public function state(Device $device): ?array
    {
        return $this->cache()->get(self::key((int) $device->id));
    }

    private function change(Device $device, callable $callback): mixed
    {
        $key = self::key((int) $device->id);

        return $this->cache()->lock($key.':lock', 15)->block(5, function () use ($key, $callback) {
            $state = $this->cache()->get($key);
            $before = $state;
            $result = $callback($state);
            if ($state !== $before && ! $this->cache()->put($key, $state, self::KEEP)) {
                throw new \RuntimeException('Roster state unavailable.');
            }

            return $result;
        });
    }

    public function available(Device $device): bool
    {
        $s = $this->state($device);

        return ! $s || time() - max($s['started'], $s['last']) >= self::COOLDOWN;
    }

    /** @param array<string,?string> $watch number => expected name, whose presence matters to the caller */
    public function start(Device $device, string $owner, string $ip, array $counts, array $watch): void
    {
        $expected = [];
        foreach ($watch as $pin => $name) {
            $expected[self::digest((string) $pin)] = $name;
        }
        $this->change($device, function (&$s) use ($owner, $ip, $counts, $expected) {
            $s = ['owner' => $owner, 'ip' => hash_hmac('sha256', $ip, (string) config('app.key')), 'started' => time(), 'last' => 0,
                'users' => $counts['users'], 'prints' => $counts['prints'], 'ack' => null, 'seen' => [], 'fingers' => [], 'watch' => $expected,
                'found' => [], 'proved' => null];
        });
    }

    public function sameSource(array $s, ?string $ip): bool
    {
        return $ip !== null && hash_equals($s['ip'], hash_hmac('sha256', $ip, (string) config('app.key')));
    }

    /**
     * Counts users in an upload while a read is open. Returns the number of lines when the
     * batch holds nothing else, so names and passwords need not reach the logs or the
     * employee import; null means "handle this upload as usual".
     */
    public function capture(Request $request, Device $device, string $table, string $body): ?int
    {
        $s = $this->state($device);
        if (! $s || $s['proved'] !== null || time() - $s['started'] >= self::LIMIT
            || ! in_array($table, ['USERINFO', 'OPERLOG', ''], true) || ! $this->sameSource($s, FingerprintHttpChannel::sourceIp($request))) {
            return null;
        }
        $users = $fingers = [];
        $only = true;
        foreach (preg_split('/\r?\n/', $body) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! preg_match($table === 'USERINFO' ? '/^\s*(?:USER\s+)?PIN\s*=\s*([^\t&]+)/i' : '/^\s*USER\s+PIN\s*=\s*([^\t&]+)/i', $line, $m)
                || preg_match('/(?:^|\t)\s*(?:TMP|Content|FID)\s*=/i', $line)) {
                $only = false;
                // Some firmware answers a user list with every fingerprint as well. Only the slot is noted here.
                if (preg_match('/^\s*FP\s+PIN\s*=\s*([^\t&]+)\t.*?\bFID\s*=\s*(\d)\b/i', $line, $fp)) {
                    $fingers[self::digest($fp[1]).':'.$fp[2]] = 1;
                }
                continue;
            }
            preg_match('/\tName\s*=\s*([^\t]*)/i', $line, $name);
            preg_match('/\t(?:Pri|Privilege)\s*=\s*(\d+)/i', $line, $pri);
            $users[self::digest($m[1])] = [trim($name[1] ?? ''), (int) ($pri[1] ?? 0)];
        }
        if (! $users && ! $fingers) {
            return null;
        }
        $this->change($device, function (&$s) use ($users, $fingers) {
            if (! $s || $s['proved'] !== null) {
                return;
            }
            $s['fingers'] += $fingers;
            foreach ($users as $digest => [$name, $pri]) {
                $s['seen'][$digest] = 1;
                if (array_key_exists($digest, $s['watch'])) {
                    $s['found'][$digest] = ['same' => DeviceEmployeeRegistrationService::sameName($name, $s['watch'][$digest]), 'privileged' => $pri !== 0];
                }
            }
            $s['last'] = time();
        });

        return $only && $users ? count($users) : null;
    }

    public function acknowledge(Device $device, string $owner, string $code): void
    {
        $this->change($device, function (&$s) use ($owner, $code) {
            if ($s && $s['owner'] === $owner && $s['ack'] === null) {
                $s['ack'] = $code;
            }
        });
    }

    /** 'waiting', 'proved', or the reason why nothing can be concluded. */
    public function verdict(Device $device, string $owner, ?array $counts, ?string $ip): string
    {
        return $this->change($device, function (&$s) use ($owner, $counts, $ip) {
            if (! $s || $s['owner'] !== $owner) {
                return 'roster_state_lost';
            }
            if ($s['proved'] !== null) {
                return 'proved';
            }
            $late = time() - $s['started'] >= self::LIMIT;
            $n = count($s['seen']);

            return match (true) {
                ! $this->sameSource($s, $ip) => 'terminal_address_changed',
                $s['ack'] !== null && $s['ack'] !== '0' => 'roster_return_'.$s['ack'],
                $n > $s['users'] => 'more_users_than_reported',
                $counts === null => $late ? 'counts_not_reported' : 'waiting',
                $counts['users'] !== $s['users'] || $counts['prints'] !== $s['prints'] => 'terminal_changed_during_read',
                $s['ack'] === '0' && $n === $s['users'] && time() - $s['last'] >= self::QUIET => ($s['proved'] = time()) ? 'proved' : 'waiting',
                default => $late ? 'roster_incomplete_'.$n.'_of_'.$s['users'] : 'waiting',
            };
        });
    }

    /** null = proven absent. Only meaningful after a 'proved' verdict. */
    public function user(array $s, string $pin): ?array
    {
        $digest = self::digest($pin);
        if ($s['proved'] === null || ! array_key_exists($digest, $s['watch'])) {
            throw new \LogicException('No proof for this number.');
        }

        return isset($s['seen'][$digest]) ? $s['found'][$digest] ?? ['same' => false, 'privileged' => true] : null;
    }

    /** True = proven empty, false = occupied, null = the terminal did not name every fingerprint it reported. */
    public function slotFree(array $s, string $pin, int|string $finger): ?bool
    {
        if (isset($s['fingers'][self::digest($pin).':'.$finger])) {
            return false;
        }

        return $s['proved'] !== null && count($s['fingers']) === $s['prints'] ? true : null;
    }

    /**
     * Is this the terminal we know? It has to name four of five numbers known to be on it. One missing number is
     * accepted on a small terminal, where a single deleted user would already be more than a fifth.
     */
    public function recognised(array $s, iterable $pins): bool
    {
        $known = [];
        foreach ($pins as $pin) {
            $known[self::digest((string) $pin)] = 1;
        }

        $named = count(array_intersect_key($known, $s['seen']));

        return $named > 0 && count($known) - $named <= max(1, intdiv(count($known), 5));
    }
}
