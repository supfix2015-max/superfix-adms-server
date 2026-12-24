<?php

namespace App\Services;

use App\Models\Device;
use App\Models\EmployeeBiometric;
use Illuminate\Support\Facades\Cache;

/**
 * Which addresses may receive commands for a terminal that cannot authenticate.
 *
 * A serial number and an address prove nothing, and some branches alternate between two internet lines. So each
 * address first has to answer a question only the terminal can: send back one fingerprint, chosen at random, that is
 * known to be on it. The answer is compared with the stored copy. No template is ever sent to an address before that.
 */
final class TerminalIdentity
{
    private const TRUST = 86400;
    private const WAIT = 90;
    private const MISSES = 5;
    private const REST = 3600;

    private function change(Device $device, callable $callback): mixed
    {
        $cache = Cache::store('file');
        $key = 'fp-http-identity:'.$device->id;

        return $cache->lock($key.':lock', 20)->block(5, function () use ($cache, $key, $callback) {
            $s = $cache->get($key) ?? ['trusted' => [], 'open' => [], 'missed' => [], 'rest' => []];
            $before = $s;
            $result = $callback($s);
            if ($s !== $before) {
                $cache->put($key, $s, self::TRUST);
            }

            return $result;
        });
    }

    private static function address(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    public function trusted(Device $device, ?string $ip): bool
    {
        $s = $ip === null ? null : Cache::store('file')->get('fp-http-identity:'.$device->id);

        return $s !== null && ($s['trusted'][self::address($ip)] ?? 0) > time();
    }

    /** The question for this address, or null while its answer is outstanding or this address failed too often. */
    public function ask(Device $device, string $ip): ?string
    {
        $address = self::address($ip);

        return $this->change($device, function (&$s) use ($device, $address) {
            foreach ($s['open'] as $run => $q) {
                if (time() - $q['sent'] >= self::WAIT) {
                    self::miss($s, $run);
                }
            }
            $s['rest'] = array_filter($s['rest'], fn ($until) => $until > time());
            if (isset($s['rest'][$address]) || count($s['open']) >= 20 || array_filter($s['open'], fn ($q) => $q['address'] === $address)) {
                return null;
            }
            // Counted per address: somebody else using the serial must not be able to lock the terminal out.
            if (count($s['missed'][$address] ?? []) >= self::MISSES) {
                unset($s['missed'][$address]);
                $s['rest'][$address] = time() + self::REST;
                TerminalRegistry::audit((string) $device->serial_number, 'fp_http_identity_failed', 'known fingerprints not returned');

                return null;
            }
            $asked = [...($s['missed'][$address] ?? []), ...array_column($s['open'], 'slot')];
            $row = collect($this->known($device))->reject(fn ($r) => in_array($r['slot'], $asked, true))->shuffle()->first();
            if (! $row) {
                return null;
            }
            $run = random_int(FingerprintHttpChannel::QUESTIONS + 1, FingerprintHttpChannel::QUESTIONS + 49000);
            $s['open'][$run] = ['address' => $address, 'slot' => $row['slot'], 'row' => $row['id'], 'sent' => time()];
            [$pin, $fid] = explode(':', $row['slot']);

            return 'C:'.FingerprintHttpChannel::probeId($run, 'read').":DATA QUERY FINGERTMP PIN=$pin\tFID=$fid";
        });
    }

    private static function miss(array &$s, int $run): void
    {
        $q = $s['open'][$run];
        unset($s['open'][$run]);
        $s['missed'][$q['address']][] = $q['slot'];
        $s['missed'] = array_slice($s['missed'], -20, null, true);
    }

    public function resting(Device $device, ?string $ip): bool
    {
        return $ip !== null && (Cache::store('file')->get('fp-http-identity:'.$device->id)['rest'][self::address($ip)] ?? 0) > time();
    }

    /** A reply without the fingerprint only means that this one is no longer there: another one is asked for. */
    public function acknowledge(Device $device, int $run, string $code): void
    {
        $this->change($device, function (&$s) use ($run, $code) {
            if ($code !== '0' && isset($s['open'][$run])) {
                self::miss($s, $run);
            }
        });
    }

    public function observe(Device $device, ?string $ip, iterable $rows): void
    {
        if (! (Cache::store('file')->get('fp-http-identity:'.$device->id)['open'] ?? [])) {
            return;
        }
        $this->change($device, function (&$s) use ($device, $ip, $rows) {
            foreach ($rows as $row) {
                foreach ($s['open'] as $run => $q) {
                    if ($row['biometric_type'] !== 'fingerprint' || $row['employee_code'].':'.$row['template_index'] !== $q['slot'] || time() - $q['sent'] >= self::WAIT) {
                        continue;
                    }
                    $stored = (string) EmployeeBiometric::query()->whereKey($q['row'])->value('template_data');
                    if (FingerprintHttpChannel::compare((string) $row['template_data'], hash('sha256', $stored), $stored) === 'differs') {
                        self::miss($s, $run);
                        continue;
                    }
                    unset($s['open'][$run]);
                    // Only the address that sent the fingerprint has shown anything. The one that was asked may be somebody else
                    // with this serial number, while the real terminal uploads the same finger for another reason. If it is the
                    // branch's other line, it gets a question of its own.
                    if ($ip !== null) {
                        $s['trusted'][self::address($ip)] = time() + self::TRUST;
                        unset($s['missed'][self::address($ip)]);
                    }
                    $s['trusted'] = array_slice(array_filter($s['trusted'], fn ($until) => $until > time()), -20, null, true);
                }
            }
        });
    }

    /**
     * Fingerprints this terminal should hold and of which the server has the template: received from it directly,
     * or listed in the saved comparison with the same version as a terminal whose copy is stored.
     *
     * @return list<array{id:int,slot:string}>
     */
    public function known(Device $device): array
    {
        $rows = EmployeeBiometric::query()->where('biometric_type', 'fingerprint')->whereNotNull('template_data')
            ->where(fn ($q) => $q->whereNull('is_valid')->orWhere('is_valid', 1))->get(['id', 'device_id', 'employee_code', 'template_index']);
        $slots = FingerprintReport::load()['slots'] ?? [];
        $out = [];
        foreach ($rows as $r) {
            $slot = $r->employee_code.':'.$r->template_index;
            $version = $slots[$slot][$device->id] ?? null;
            if (preg_match('/^[1-9]\d{0,23}:[0-9]$/D', $slot) && ((int) $r->device_id === (int) $device->id
                || ($version !== null && $version === ($slots[$slot][$r->device_id] ?? null)))) {
                $out[$slot] = ['id' => (int) $r->id, 'slot' => $slot];
            }
        }

        return array_values($out);
    }
}
