<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;

/**
 * One open question per terminal: "is this number registered on you, and under which name?"
 * Only whether the name is the expected one is kept. Names, passwords and cards are not stored.
 */
final class TerminalUserQuestion
{
    private static function key(Device $device): string
    {
        return 'fp-http-user:'.$device->id;
    }

    public function state(Device $device): ?array
    {
        return Cache::store('file')->get(self::key($device));
    }

    /** $about: the person the owner really wants to know about, when this question is only a control. */
    public function open(Device $device, string $owner, string $pin, ?string $name, ?string $about = null): string
    {
        $last = $this->state($device);
        $about ??= $pin;
        // An answer that arrives late still counts for as long as the same owner is asking.
        $found = $last && $last['owner'] === $owner && $last['about'] === $about ? $last['found'] : null;
        Cache::store('file')->put(self::key($device), ['owner' => $owner, 'pin' => $pin, 'name' => $name, 'at' => time(), 'about' => $about, 'found' => $found,
            'user' => null, 'others' => 0, 'code' => null, 'acked' => null], 1800);

        return "DATA QUERY USERINFO PIN=$pin";
    }

    private function change(Device $device, callable $callback): void
    {
        $cache = Cache::store('file');
        $cache->lock(self::key($device).':lock', 15)->block(5, function () use ($cache, $device, $callback) {
            if ($s = $cache->get(self::key($device))) {
                $callback($s);
                $cache->put(self::key($device), $s, 1800);
            }
        });
    }

    public function acknowledge(Device $device, string $owner, string $code): void
    {
        $this->change($device, function (&$s) use ($owner, $code) {
            if ($s['owner'] === $owner && $s['code'] === null) {
                [$s['code'], $s['acked']] = [$code, time()];
            }
        });
    }

    /** Terminals cut long names off and may hold a number without a name. Neither says that somebody else has the number. */
    private static function fits(string $onTerminal, ?string $expected): bool
    {
        $clean = fn (string $v) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v)));
        [$a, $b] = [$clean($onTerminal), $clean((string) $expected)];

        return $expected !== null && ($a === '' || $a === $b || (strlen($a) >= 20 && str_starts_with($b, $a)));
    }

    /**
     * Reads the answer out of an upload. Returns the number of lines when it holds nothing but users, so that
     * names and passwords need not reach the logs or the employee import; null means "handle it as usual".
     */
    public function capture(Device $device, string $table, string $body): ?int
    {
        $s = $this->state($device);
        if (! $s || time() - $s['at'] >= 600 || ! in_array($table, ['USERINFO', 'OPERLOG', ''], true)) {
            return null;
        }
        $lines = $others = 0;
        $user = $found = null;
        $only = true;
        foreach (preg_split('/\r?\n/', $body) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! preg_match($table === 'USERINFO' ? '/^\s*(?:USER\s+)?PIN\s*=\s*([^\t&]+)/i' : '/^\s*USER\s+PIN\s*=\s*([^\t&]+)/i', $line, $m)
                || preg_match('/(?:^|\t)\s*(?:TMP|Content|FID)\s*=/i', $line)) {
                $only = false;
                continue;
            }
            $lines++;
            // 007 and 7 count as one number: the cautious reading when absence matters.
            $pin = ltrim(trim($m[1]), '0');
            preg_match('/\tName *= *([^\t]*)/i', $line, $name);
            $entry = ['same' => self::fits(trim($name[1] ?? ''), $s['name'])];
            if ($pin === ltrim($s['about'], '0')) {
                $found = $entry;
            }
            if ($pin !== ltrim($s['pin'], '0')) {
                $others++;
                continue;
            }
            $user = $entry;
        }
        if (! $lines) {
            return null;
        }
        $this->change($device, function (&$now) use ($s, $user, $found, $others) {
            if ($now['owner'] === $s['owner']) {
                $now['user'] = $user ?? $now['user'];
                $now['found'] = $found ?? $now['found'];
                $now['others'] += $others;
            }
        });

        return $only ? $lines : null;
    }
}
