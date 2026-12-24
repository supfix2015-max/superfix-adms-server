<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Who may use the plain-HTTP fingerprint path, and how its commands are numbered.
 * Mode is off (default), probe (read-only) or deliver.
 *
 * Serial, address and answers are plausibility controls, NOT authentication or encryption:
 * whoever can read the HTTP path can read a template that crosses it.
 */
final class FingerprintHttpChannel
{
    /** 1300000000-1399999999. The other ranges belong to the ledger, previews, scans and enrollment. */
    private const JOBS = 1300000000;
    private const PROBES = 1395000000;
    private const END = 1400000000;
    public const PHASES = ['ros' => 0, 'pre' => 1, 'usr' => 2, 'fp' => 3, 'rb' => 4, 'ask' => 5, 'ctl' => 6, 'chk' => 7];
    /** Numbered in the part of a job's range that a fourth attempt would have used. */
    private const MORE = ['fct' => 0, 'fck' => 1];
    public const STEPS = ['read' => 0, 'roster' => 1, 'empty' => 2, 'user' => 3];
    /** Runs above this number are questions of TerminalIdentity. */
    public const QUESTIONS = 1200000;

    public static function mode(): string
    {
        $mode = strtolower(trim((string) config('zkteco.fingerprint_http_mode', 'off')));

        return in_array($mode, ['probe', 'deliver'], true) ? $mode : 'off';
    }

    public static function direct(): bool
    {
        return strtolower(trim((string) config('zkteco.fingerprint_http_proof', 'roster'))) === 'direct';
    }

    public static function listed(string $serial): bool
    {
        return self::mode() !== 'off' && $serial !== '' && in_array($serial, config('zkteco.fingerprint_http_serials', []), true);
    }

    // ---- Command IDs. Unique per job, attempt and phase, so an old reply can never answer a new question.

    public static function jobId(int $job, int $attempt, string $phase): int
    {
        if ($job < 1 || $job >= 2900000 || $attempt < 1 || $attempt > 3) {
            throw new \InvalidArgumentException('Job outside the command ID range.');
        }

        return self::JOBS + 32 * $job + (isset(self::MORE[$phase]) ? 24 + 2 * ($attempt - 1) + self::MORE[$phase] : 8 * ($attempt - 1) + self::PHASES[$phase]);
    }

    public static function probeId(int $run, string $step): int
    {
        return self::PROBES + 4 * $run + self::STEPS[$step];
    }

    /** ['job', job, attempt, phase], ['probe', run, step] or null. */
    public static function decode(array $record): ?array
    {
        $id = trim((string) ($record['ID'] ?? $record['CmdID'] ?? $record['id'] ?? ''));
        if (! preg_match('/^\d{10}$/D', $id) || (int) $id < self::JOBS || (int) $id >= self::END) {
            return null;
        }
        if ((int) $id >= self::PROBES) {
            $n = (int) $id - self::PROBES;

            return ['probe', intdiv($n, 4), array_search($n % 4, self::STEPS, true)];
        }
        $n = (int) $id - self::JOBS;

        if ($n % 32 >= 24) {
            return ['job', intdiv($n, 32), intdiv($n % 32 - 24, 2) + 1, array_search($n % 2, self::MORE, true)];
        }

        return ['job', intdiv($n, 32), intdiv($n % 32, 8) + 1, array_search($n % 8, self::PHASES, true)];
    }

    // ---- Request checks

    /** Counts the terminal reports in this very request. Remembered values are never used as evidence. */
    public static function counts(Request $request): ?array
    {
        $info = array_change_key_case($request->query(), CASE_LOWER)['info'] ?? null;
        $parsed = FingerprintTerminalInfo::parse(['info' => $info]);
        if ($parsed['users'] === null || $parsed['prints'] === null) {
            return null;
        }

        return ['users' => $parsed['users'], 'prints' => $parsed['prints'], 'version' => substr(trim(explode(',', (string) $info)[0]), 0, 60)];
    }

    public static function sourceIp(Request $request): ?string
    {
        $ip = FingerprintReviewService::verifiedSourceIp((string) $request->server('REMOTE_ADDR'),
            (string) $request->header('X-Forwarded-For', ''), config('zkteco.registry_proxies', []));

        // A private address here is the reverse proxy: every terminal would look identical.
        return $ip && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? $ip : null;
    }

    /** Fixed reason code when this request may not take part; null when it may. In direct mode TerminalIdentity judges the address. */
    public function denial(Request $request, Device $device): ?string
    {
        $serial = (string) $device->serial_number;
        if (! self::listed($serial)) {
            return 'serial_not_listed';
        }
        $query = $request->query();
        $sent = $query['SN'] ?? $query['sn'] ?? null;
        if (strcasecmp($request->getHost(), (string) config('adms_instance.device_host')) !== 0
            || ! in_array(trim($request->path(), '/'), ['iclock/getrequest', 'iclock/devicecmd', 'iclock/cdata'], true)) {
            return 'unexpected_endpoint';
        }
        if (! is_string($sent) || ! hash_equals($serial, $sent)
            || (isset($query['SN'], $query['sn']) && $query['SN'] !== $query['sn'])) {
            return 'serial_mismatch';
        }
        $row = TerminalRegistry::row($serial);
        if (! $row) {
            return 'registry_record_missing';
        }
        if (! TerminalPolicy::allows($row, 'fingerprints') || (self::mode() === 'deliver' && ! TerminalPolicy::allows($row, 'sync_out'))) {
            return 'registry_permission_off';
        }
        $ip = self::sourceIp($request);
        if ($ip === null) {
            return 'source_ip_unresolved';
        }
        $bound = config('zkteco.fingerprint_review_trusted_sources', []);
        if (array_key_exists($serial, $bound)) {
            return hash_equals((string) $bound[$serial], $ip) ? null : 'source_ip_mismatch';
        }
        if (self::direct()) {
            return null;
        }
        // No fixed address: require one address to have been stable, with no second
        // client recently using the same serial from somewhere else.
        if (! hash_equals((string) $row->last_ip, $ip)) {
            return 'source_ip_changed';
        }
        if ((int) $row->overlap_at > time() - 86400) {
            return 'serial_seen_from_two_addresses';
        }
        $minutes = max(1, (int) config('zkteco.fingerprint_http_ip_stable_minutes', 10));
        $recent = TerminalRegistry::db()->table(TerminalRegistry::EVENTS)->where('serial', $serial)
            ->whereIn('event_name', ['first_contact', 'ip_change', 'rapid_ip_change', 'forwarded_ip_baseline'])
            ->where('recorded_at', '>', gmdate('Y-m-d H:i:s', time() - 60 * $minutes))->exists();

        return $recent ? 'source_ip_not_yet_stable' : null;
    }

    /** Leaves the reason for the last decision, so a held job is never silent. */
    public static function note(Device $device, ?string $reason): void
    {
        Cache::store('file')->put('fp-http-poll:'.$device->id, ['at' => time(), 'reason' => $reason], 86400);
    }

    public static function lastNote(Device $device): ?array
    {
        return Cache::store('file')->get('fp-http-poll:'.$device->id);
    }

    public static function compare(string $actual, string $hash, string $expected): string
    {
        if (hash_equals(strtoupper($hash), strtoupper(hash('sha256', $actual)))) {
            return 'exact';
        }
        $a = base64_decode($actual, true);
        $b = base64_decode($expected, true);

        // Some firmware pads the binary record. Anything beyond trailing zero bytes is a difference.
        return $a && $b && hash_equals(strtoupper($hash), strtoupper(hash('sha256', $expected)))
            && rtrim($a, "\0") === rtrim($b, "\0") ? 'equivalent' : 'differs';
    }
}
