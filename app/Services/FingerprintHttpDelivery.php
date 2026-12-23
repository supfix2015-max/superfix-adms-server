<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approved fingerprint delivery for terminals that only speak plain HTTP and
 * cannot send a token. OFF by default and limited to explicitly listed serials.
 *
 * A job is never "done" because of an acknowledgement. Each one runs:
 *   read slot (must be empty) -> [user] -> template -> read slot back -> compare
 *
 * Serial, source IP and command IDs are plausibility controls, NOT
 * authentication or encryption: whoever can read the HTTP path can read the template.
 */
final class FingerprintHttpDelivery
{
    /** Query IDs. 12xxxxxxxx stays with the ledger, 14-16xxxxxxxx with previews, scans and enrollment. */
    private const QUERY_BASE = 1300000000;
    private const QUERY_END = 1400000000;
    private const QUERIES = ['cal' => 0, 'pre' => 1, 'rb' => 2];
    private const TAG = '/^http:([a-z]+)(\+?):([1-9]):([uf]):([no])(?::([A-Za-z0-9_-]{1,40}))?$/D';
    public const MAX_ATTEMPTS = 3;
    private const TIMEOUT = 300;
    /** Time left for an upload that arrives after the query was acknowledged. */
    private const GRACE = 45;

    public function __construct(private FingerprintReviewService $review) {}

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    private function rows()
    {
        return $this->db()->table(FingerprintReviewService::TABLE);
    }

    // ---- Channel -----------------------------------------------------------

    public static function listed(string $serial): bool
    {
        return config('zkteco.fingerprint_http_delivery', false) === true && $serial !== ''
            && in_array($serial, config('zkteco.fingerprint_http_serials', []), true);
    }

    /** Only approvals recorded after this moment are eligible; older pending jobs are never released by the switch. */
    public static function notBefore(): ?int
    {
        $value = trim((string) config('zkteco.fingerprint_http_not_before', ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return null;
        }
        $time = strtotime($value.' UTC');

        return $time !== false && $time <= time() ? $time : null;
    }

    public function sourceIp(Request $request): ?string
    {
        $ip = FingerprintReviewService::verifiedSourceIp((string) $request->server('REMOTE_ADDR'),
            (string) $request->header('X-Forwarded-For', ''), config('zkteco.registry_proxies', []));

        // A private address here is the reverse proxy: every terminal would look identical.
        return $ip && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? $ip : null;
    }

    /** Fixed reason code when this request may not carry a delivery; null when it may. */
    public function denial(Request $request, Device $device): ?string
    {
        $serial = (string) $device->serial_number;
        if (! self::listed($serial)) {
            return 'serial_not_listed';
        }
        if (self::notBefore() === null) {
            return 'not_before_missing';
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
        if (! TerminalPolicy::allows($row, 'sync_out') || ! TerminalPolicy::allows($row, 'fingerprints')) {
            return 'registry_permission_off';
        }

        return $this->ipDenial($serial, $row, $this->sourceIp($request));
    }

    private function ipDenial(string $serial, object $row, ?string $ip): ?string
    {
        if ($ip === null) {
            return 'source_ip_unresolved';
        }
        $bound = config('zkteco.fingerprint_review_trusted_sources', []);
        if (array_key_exists($serial, $bound)) {
            return hash_equals((string) $bound[$serial], $ip) ? null : 'source_ip_mismatch';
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
        $recent = $this->db()->table(TerminalRegistry::EVENTS)->where('serial', $serial)
            ->whereIn('event_name', ['first_contact', 'ip_change', 'rapid_ip_change', 'forwarded_ip_baseline'])
            ->where('recorded_at', '>', gmdate('Y-m-d H:i:s', time() - 60 * $minutes))->exists();

        return $recent ? 'source_ip_not_yet_stable' : null;
    }

    private function allowed(Request $request, Device $device): bool
    {
        $reason = $this->denial($request, $device);
        if ($request->is('iclock/getrequest')) {
            // Every poll leaves the reason it was refused, so a held job is never silent.
            Cache::store('file')->put(self::noteKey($device), ['at' => time(), 'reason' => $reason], 86400);
        }

        return $reason === null;
    }

    public static function noteKey(Device $device): string
    {
        return 'fp-http-poll:'.$device->id;
    }

    // ---- Job tags ----------------------------------------------------------

    public static function tag(?string $value): ?array
    {
        if (! preg_match(self::TAG, (string) $value, $m)) {
            return null;
        }

        return ['phase' => $m[1], 'acked' => $m[2] === '+', 'attempt' => (int) $m[3], 'user' => $m[4] === 'u', 'kind' => $m[5], 'note' => $m[6] ?? null];
    }

    public static function pack(array $t): string
    {
        return "http:{$t['phase']}".(! empty($t['acked']) ? '+' : '').":{$t['attempt']}:".($t['user'] ? 'u' : 'f').":{$t['kind']}"
            .(! empty($t['note']) ? ':'.$t['note'] : '');
    }

    public static function queryId(int $job, string $phase): int
    {
        if ($job < 1 || $job >= 33000000) {
            throw new \InvalidArgumentException('Job outside the query ID range.');
        }

        return self::QUERY_BASE + 3 * $job + self::QUERIES[$phase];
    }

    private function save(object $job, string $state, array $tag, bool $sent = false): void
    {
        $values = ['state' => $state, 'last_result' => self::pack($tag), 'updated_at' => now('UTC')];
        if ($sent) {
            $values['sent_at'] = now('UTC');
        }
        $this->rows()->where('id', $job->id)->update($values);
        $job->updated_at = $values['updated_at']->format('Y-m-d H:i:s');
        $job->state = $state;
        $job->last_result = self::pack($tag);
        if (in_array($state, ['done', 'already_present', 'failed', 'unknown', 'conflict', 'stale'], true)) {
            TerminalRegistry::audit($job->target_serial, 'fp_http_'.$state, "job {$job->id} ".self::pack($tag));
        }
    }

    // ---- Poll --------------------------------------------------------------

    /** Returns the next command, 'OK' to hold the terminal, or null when there is nothing to do here. */
    public function poll(Request $request, Device $device): ?string
    {
        if (! self::listed((string) $device->serial_number) || ! $this->allowed($request, $device) || ! $this->review->ready()) {
            return null;
        }
        $roster = app(DeviceRosterPreviewService::class)->state((string) $device->serial_number);
        if (FingerprintScan::windowOpen(app(FingerprintScan::class)->state($device)) || ($roster && $roster['status'] !== 'closed')) {
            return null;
        }

        return $this->db()->transaction(function () use ($device) {
            $locked = Device::query()->whereKey($device->id)->lockForUpdate()->first();
            if (! $locked || $locked->serial_number !== $device->serial_number || $locked->status !== Device::STATUS_ACTIVE) {
                return null;
            }
            $queue = fn () => $this->rows()->where('target_device_id', $device->id)->where('target_serial', $device->serial_number);
            $queue()->whereIn('state', ['sent_user', 'sent_fp'])
                ->where(fn ($q) => $q->whereNull('last_result')->orWhere('last_result', 'not like', 'http:%'))
                ->where('sent_at', '<', now('UTC')->subMinutes(5))
                ->update(['state' => 'unknown', 'last_result' => 'ack_timeout_no_retry', 'updated_at' => now('UTC')]);
            $job = $queue()->whereIn('state', ['sent_user', 'sent_fp'])->orderBy('id')->lockForUpdate()->first();
            if ($job && $this->waiting($job)) {
                return 'OK';
            }
            $job = $this->pending($queue);
            if (! $job) {
                return null;
            }
            $tag = self::tag($job->last_result);
            if ($tag['phase'] === 'verify') {
                return $this->query($job, 'rb', $job->employee_code);
            }
            if ($tag['kind'] === 'o') {
                return $this->office($locked, $job);
            }
            $next = $this->review->next($locked, null, false, (int) $job->id);
            if ($next === null) {
                // A failed ledger check writes its own reason; keep it together with the attempt count.
                $now = $this->rows()->where('id', $job->id)->first();
                if (! self::tag($now->last_result)) {
                    $this->save($now, $now->state, ['phase' => 'blocked',
                        'note' => substr((string) preg_replace('/[^A-Za-z0-9_-]/', '_', $now->last_result ?: $now->state), 0, 40)] + $tag);
                }
            }

            return $next['payload'] ?? null;
        }, 3);
    }

    private function pending(callable $queue): ?object
    {
        $open = fn () => $queue()->whereIn('state', ['pending_user', 'pending_fp'])->orderBy('id')->lockForUpdate();
        $mine = $open()->where('last_result', 'like', 'http:%')->get();
        // Finish a started job, above all its read-back, before opening another one.
        $job = $mine->first(fn ($j) => in_array(self::tag($j->last_result)['phase'] ?? '', ['verify', 'clear', 'calok'], true)) ?? $mine->first();
        if ($job) {
            return $job;
        }
        $since = self::notBefore();
        $job = $since === null ? null : $open()->where('created_at', '>=', gmdate('Y-m-d H:i:s', $since))
            ->where(fn ($q) => $q->whereNull('last_result')->orWhere('last_result', 'fleet_review'))->first();
        if ($job) {
            $this->save($job, $job->state, ['phase' => 'new', 'attempt' => 1, 'user' => $job->state === 'pending_user', 'kind' => 'n']);
        }

        return $job;
    }

    /** True while a sent command is still open. Closes it when its time is up. */
    private function waiting(object $job): bool
    {
        $tag = self::tag($job->last_result);
        if (! $tag) {
            return true;
        }
        if ($tag['acked'] && strtotime($job->updated_at.' UTC') <= time() - self::GRACE) {
            $this->absent($job, $tag);

            return false;
        }
        if (strtotime($job->sent_at.' UTC') <= time() - self::TIMEOUT) {
            $this->save($job, 'unknown', ['note' => 'no_ack_'.$tag['phase'], 'phase' => 'timeout', 'acked' => false] + $tag);

            return false;
        }

        return true;
    }

    /** The terminal answered the query but returned no template for this slot. */
    private function absent(object $job, array $tag): void
    {
        $tag['acked'] = false;
        match ($tag['phase']) {
            'pre' => $this->save($job, $tag['user'] ? 'pending_user' : 'pending_fp', ['phase' => 'clear'] + $tag),
            // The important one: an earlier "Return=0" for the template meant nothing.
            'rb' => $this->save($job, 'unknown', ['phase' => 'absent', 'note' => 'acknowledged_but_not_stored'] + $tag),
            default => $this->save($job, 'failed', ['phase' => 'calfail', 'note' => 'known_slot_not_returned'] + $tag),
        };
    }

    private function query(object $job, string $phase, string $pin): string
    {
        $tag = self::tag($job->last_result);
        $this->save($job, 'sent_fp', ['phase' => $phase, 'acked' => false, 'note' => null] + $tag, true);

        return 'C:'.self::queryId((int) $job->id, $phase).":DATA QUERY FINGERTMP PIN=$pin\tFID={$job->finger_slot}";
    }

    /** Called by FingerprintReviewService::next() once every ledger, identity and version check has passed. */
    public function step(object $job, EmployeeBiometric $row, Device $source, Device $target): ?array
    {
        $tag = self::tag($job->last_result);
        if ($reason = $this->templateIssue($row, $source, $target)) {
            $this->save($job, 'failed', ['phase' => 'blocked', 'note' => $reason] + $tag);

            return null;
        }
        // "Empty" is only trusted for a short time.
        if ($tag['phase'] !== 'clear' || strtotime($job->updated_at.' UTC') < time() - 600) {
            $payload = $tag['kind'] === 'o' && ! in_array($tag['phase'], ['calok', 'clear'], true)
                ? $this->query($job, 'cal', (string) $row->employee_code)
                : $this->query($job, 'pre', (string) $job->employee_code);

            return ['id' => null, 'kind' => 'QUERY', 'payload' => $payload];
        }
        $user = $job->state === 'pending_user';
        $wire = FingerprintReviewService::ledgerId((int) $job->id, ! $user);
        $payload = $user
            ? "C:$wire:DATA UPDATE USERINFO PIN={$job->employee_code}\tName={$job->user_name}\tPri=0"
            : "C:$wire:DATA UPDATE FINGERTMP PIN={$job->employee_code}\tFID={$job->finger_slot}\tSize=".$this->size($row)."\tValid=1\tTMP={$row->template_data}";
        $this->save($job, $user ? 'sent_user' : 'sent_fp', ['phase' => $user ? 'usr' : 'fp', 'note' => null] + $tag, true);

        return ['id' => $wire, 'kind' => $user ? 'USERINFO' : 'FINGERTMP', 'payload' => $payload];
    }

    private function size(EmployeeBiometric $row): int
    {
        return (int) ($row->data_size ?: strlen((string) $row->template_data));
    }

    private function templateIssue(EmployeeBiometric $row, Device $source, Device $target): ?string
    {
        $data = (string) $row->template_data;
        foreach (array_keys((array) $row->raw_payload) as $key) {
            // Unified BIODATA templates are a different wire format from FINGERTMP.
            if (stripos((string) $key, 'biodata') === 0) {
                return 'source_is_biodata_format';
            }
        }
        // Firmware documents Size as either the text or the decoded length. Re-send what
        // the source terminal reported, but never a number that matches neither.
        if (! in_array($this->size($row), [strlen($data), strlen((string) base64_decode($data, true))], true)) {
            return 'size_does_not_match_template';
        }
        if ($source->id === $target->id) {
            return null;
        }
        $a = FingerprintTerminalInfo::parse((array) $source->raw_config)['algorithm'];
        $b = FingerprintTerminalInfo::parse((array) $target->raw_config)['algorithm'];

        return match (true) {
            $a === null || $b === null => 'algorithm_not_reported',
            $a !== $b => 'algorithm_mismatch',
            default => null,
        };
    }

    // ---- Replies -----------------------------------------------------------

    /** Null = not ours. True = consumed (including late, duplicate or untrusted replies, which change nothing). */
    public function acknowledge(Request $request, Device $device, array $record): ?bool
    {
        if (! self::listed((string) $device->serial_number)) {
            return null;
        }
        $id = trim((string) ($record['ID'] ?? $record['CmdID'] ?? $record['id'] ?? ''));
        $code = trim((string) ($record['Return'] ?? $record['return'] ?? ''));
        if (! ctype_digit($id) || strlen($id) > 10) {
            return null;
        }
        $wire = (int) $id;
        if ($wire > self::QUERY_BASE && $wire < self::QUERY_END) {
            $jobId = intdiv($wire - self::QUERY_BASE, 3);
            $phase = array_search(($wire - self::QUERY_BASE) % 3, self::QUERIES, true);
        } elseif (($ledger = FingerprintReviewService::ledgerJob($record)) !== null) {
            [$jobId, $phase] = [$ledger[0], $ledger[1] ? 'fp' : 'usr'];
        } else {
            return null;
        }

        return $this->db()->transaction(function () use ($request, $device, $jobId, $phase, $code) {
            $job = $this->rows()->where('id', $jobId)->where('target_device_id', $device->id)
                ->where('target_serial', $device->serial_number)->lockForUpdate()->first();
            $tag = self::tag($job?->last_result);
            if (! $tag) {
                return in_array($phase, ['fp', 'usr'], true) ? null : true;
            }
            if (! in_array($job->state, ['sent_user', 'sent_fp'], true) || $tag['phase'] !== $phase || $tag['acked']
                || ! preg_match('/^-?\d{1,9}$/D', $code) || $this->denial($request, $device) !== null) {
                return true;
            }
            $tag['note'] = null;
            if (isset(self::QUERIES[$phase])) {
                if ($code === '0') {
                    $this->save($job, 'sent_fp', ['acked' => true] + $tag);
                } elseif ($phase !== 'cal' && in_array((int) $code, config('zkteco.fingerprint_http_empty_codes', []), true)) {
                    $this->absent($job, $tag);
                } else {
                    $this->save($job, $phase === 'rb' ? 'unknown' : 'failed', ['phase' => 'noread', 'note' => $phase.'_return_'.$code] + $tag);
                }
            } elseif ($code !== '0') {
                $this->save($job, 'failed', ['phase' => 'rejected', 'note' => $phase.'_return_'.$code] + $tag);
            } else {
                $this->save($job, 'pending_fp', ['phase' => $phase === 'usr' ? 'clear' : 'verify'] + $tag);
            }

            return true;
        }, 3);
    }

    /** Compare what the terminal says is in the slot. Runs after normal storage; never changes it. */
    public function observe(Request $request, Device $device, iterable $rows): void
    {
        if (! self::listed((string) $device->serial_number) || $this->denial($request, $device) !== null || ! $this->review->ready()) {
            return;
        }
        $this->db()->transaction(function () use ($device, $rows) {
            $job = $this->rows()->where('target_device_id', $device->id)->where('target_serial', $device->serial_number)
                ->where('state', 'sent_fp')->where('last_result', 'like', 'http:%')->orderBy('id')->lockForUpdate()->first();
            $tag = self::tag($job?->last_result);
            if (! $tag || ! isset(self::QUERIES[$tag['phase']])) {
                return;
            }
            $source = EmployeeBiometric::query()->find($job->source_biometric_id);
            $pin = $tag['phase'] === 'cal' ? (string) $source?->employee_code : (string) $job->employee_code;
            foreach ($rows as $row) {
                if ($row['biometric_type'] !== 'fingerprint' || (string) $row['employee_code'] !== $pin
                    || (string) $row['template_index'] !== (string) $job->finger_slot || empty($row['template_data'])) {
                    continue;
                }
                $result = $row['is_valid'] === false ? 'differs'
                    : self::compare((string) $row['template_data'], trim((string) $job->version_hash), (string) $source?->template_data);
                $this->conclude($job, ['acked' => false, 'note' => $result] + $tag, $result !== 'differs');

                return;
            }
        }, 3);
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

    private function conclude(object $job, array $tag, bool $same): void
    {
        match ($tag['phase']) {
            'cal' => $same
                ? $this->save($job, $tag['user'] ? 'pending_user' : 'pending_fp', ['phase' => 'calok'] + $tag)
                : $this->save($job, 'failed', ['phase' => 'calfail', 'note' => 'read_back_not_stable'] + $tag),
            'pre' => $same
                ? $this->save($job, 'already_present', ['phase' => 'present'] + $tag)
                : $this->save($job, 'conflict', ['phase' => 'occupied', 'note' => 'slot_holds_another_template'] + $tag),
            default => $same
                ? $this->save($job, 'done', ['phase' => 'verified'] + $tag)
                : $this->save($job, 'unknown', ['phase' => 'mismatch', 'note' => 'stored_template_differs'] + $tag),
        };
    }

    // ---- Operator actions --------------------------------------------------

    private function require(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['fp_http' => $message]);
        }
    }

    /** A retry always starts by reading the slot again, so it cannot create a duplicate. */
    public function retry(int $id, int $actor): void
    {
        $this->require($actor > 0, 'An operator is required.');
        $this->db()->transaction(function () use ($id, $actor) {
            $job = $this->rows()->where('id', $id)->lockForUpdate()->first();
            $this->require($job && in_array($job->state, ['failed', 'unknown', 'stale'], true), 'Only failed, unknown or stale jobs can be retried.');
            $this->require(self::listed($job->target_serial), 'HTTP delivery is not enabled for this terminal.');
            $tag = self::tag($job->last_result) ?? ['attempt' => 1, 'user' => false, 'kind' => 'n'];
            $this->require($tag['attempt'] < self::MAX_ATTEMPTS, 'Attempt limit reached. Investigate the terminal.');
            $this->save($job, $tag['user'] ? 'pending_user' : 'pending_fp',
                ['phase' => 'again', 'acked' => false, 'attempt' => $tag['attempt'] + 1, 'note' => null] + $tag);
            TerminalRegistry::audit($job->target_serial, 'fp_http_retry', "job $id attempt ".($tag['attempt'] + 1), $actor);
        });
    }

    /**
     * Office loop: copies the reviewed TEST finger of the office terminal to a second,
     * unused TEST number on that same terminal. No branch and no employee is involved.
     */
    public function queueOffice(int $biometric, string $pin, int $actor): int
    {
        $this->require($actor > 0 && $this->review->ready(), 'Delivery unavailable.');
        $this->require(self::listed(EmployeeEnrollment::OFFICE_SERIAL) && self::notBefore() !== null, 'HTTP delivery is not enabled for the office terminal.');

        return $this->db()->transaction(function () use ($biometric, $pin, $actor) {
            $device = Device::query()->where('serial_number', EmployeeEnrollment::OFFICE_SERIAL)->lockForUpdate()->limit(2)->get();
            $this->require($device->count() === 1 && $device->first()->status === Device::STATUS_ACTIVE, 'Office terminal is not active.');
            $device = $device->first();
            $row = EmployeeBiometric::query()->whereKey($biometric)->lockForUpdate()->first();
            $this->require($row && $this->officeSource($row, $device), 'Use the office TEST finger after approving it as a source on the dashboard.');
            $this->require($pin !== (string) $row->employee_code && app(EmployeeEnrollment::class)->officePinFree($pin), 'Choose an unused TEST number.');
            $this->require(! $this->rows()->where('target_device_id', $device->id)
                ->whereIn('state', ['pending_user', 'pending_fp', 'sent_user', 'sent_fp'])->exists(), 'Another office delivery is open.');
            $hash = strtoupper(hash('sha256', (string) $row->template_data));
            $this->require(! $this->rows()->where('source_biometric_id', $row->id)->where('version_hash', $hash)
                ->where('target_device_id', $device->id)->exists(), 'This template was already used. Retry that job or capture a new TEST finger.');
            $id = (int) $this->rows()->insertGetId([
                'source_biometric_id' => $row->id, 'version_hash' => $hash, 'source_device_id' => $device->id,
                'target_device_id' => $device->id, 'target_serial' => $device->serial_number, 'employee_code' => $pin,
                'user_name' => 'TEST HTTP', 'finger_slot' => (int) $row->template_index, 'approved_by' => $actor, 'state' => 'pending_user',
                'last_result' => 'http:new:1:u:o', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            TerminalRegistry::audit($device->serial_number, 'fp_http_office_test', "job $id", $actor);

            return $id;
        });
    }

    private function officeSource(EmployeeBiometric $row, Device $device): bool
    {
        // A punch with the TEST number leaves a "User 9090xx" placeholder. Any real name means a real person.
        $person = $row->employee_id ? Employee::withTrashed()->find($row->employee_id) : null;
        if ($row->employee_id && $person?->name !== 'User '.$row->employee_code) {
            return false;
        }

        return (int) $row->device_id === (int) $device->id && $row->biometric_type === 'fingerprint'
            && in_array((string) $row->employee_code, OfficeEnrollmentTest::CANDIDATES, true)
            && preg_match('/^[0-9]$/D', (string) $row->template_index) === 1 && $row->is_valid !== false
            && app(OfficeFingerprintInbox::class)->approved((int) $row->id, strtoupper(hash('sha256', (string) $row->template_data)));
    }

    private function office(Device $device, object $job): ?string
    {
        $row = EmployeeBiometric::query()->whereKey($job->source_biometric_id)->lockForUpdate()->first();
        $pin = (string) $job->employee_code;
        $safe = $device->serial_number === EmployeeEnrollment::OFFICE_SERIAL && $row && $this->officeSource($row, $device)
            && hash_equals(trim($job->version_hash), strtoupper(hash('sha256', (string) $row->template_data)))
            && in_array($pin, OfficeEnrollmentTest::CANDIDATES, true) && $pin !== (string) $row->employee_code
            && ! DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber', $pin)->exists();
        if (! $safe) {
            $this->save($job, 'stale', ['phase' => 'blocked', 'note' => 'office_test_changed'] + self::tag($job->last_result));

            return null;
        }

        return $this->step($job, $row, $device, $device)['payload'] ?? null;
    }
}
