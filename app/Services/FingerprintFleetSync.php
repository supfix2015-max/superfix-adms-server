<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One view of which stored fingerprint is missing on which terminal, and the operator's approval to send it:
 * everything, one terminal (a new branch), or single people and terminals.
 *
 * "Missing" here means that nothing shows it on the terminal. It is a plan, not evidence: every approved copy goes
 * through FingerprintHttpDelivery, which asks the terminal itself before it writes and never replaces anything.
 */
final class FingerprintFleetSync
{
    /** Approvals from here. Only the HTTP delivery may send them, because it proves absence before adding a person. */
    public const MARK = 'fleet_sync';
    private const OPEN = ['pending_user', 'pending_fp', 'sent_user', 'sent_fp'];
    private const THERE = ['done', 'already_present'];
    /** Cell states that "approve all" sends, and the one that only an explicit choice sends. */
    public const SENDABLE = ['missing', 'failed'];
    public const BY_HAND = ['missing', 'failed', 'conflict'];
    private const RUN_TTL = 3600;

    public function __construct(
        private FingerprintReviewService $review,
        private FingerprintInventory $inventory,
        private FingerprintScan $scan,
        private TerminalIdentity $identity,
    ) {}

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    private function rows()
    {
        return $this->db()->table(FingerprintReviewService::TABLE);
    }

    // ---- What is where -----------------------------------------------------

    /** Why nothing can be sent to this terminal now, or null. */
    public function blocker(Device $device): ?string
    {
        $serial = (string) $device->serial_number;

        return match (true) {
            ! TerminalRegistry::allows($serial, 'sync_out') || ! TerminalRegistry::allows($serial, 'fingerprints') => 'Not allowed to receive fingerprints. Change it in Device Management.',
            ! FingerprintHttpDelivery::delivers($serial) => 'Not on the delivery list of the server (ZKTECO_FINGERPRINT_HTTP_SERIALS).',
            FingerprintTerminalInfo::parse((array) $device->raw_config)['algorithm'] === null => 'Has not reported its fingerprint version yet. It does so after it connects.',
            $this->identity->known($device) === [] => 'New terminal: the server cannot recognise it yet. Enroll one finger on the terminal itself first, with an unused test number.',
            default => null,
        };
    }

    /**
     * devices[id] => [name, serial, status, blocker, scan, unsaved]
     * people[code] => [name, reason, slots[slot] => [reason, source, hash, cells[device] => [state, note]]]
     */
    public function snapshot(): array
    {
        $targets = $this->review->targets()->keyBy('id');
        $full = Device::query()->whereIntegerInRaw('id', $targets->keys()->all())->get()->keyBy('id');
        $devices = $slots = [];
        $algorithm = [];
        foreach ($targets as $id => $target) {
            $scan = $this->scan->state($target);
            $algorithm[$id] = FingerprintTerminalInfo::parse((array) $full[$id]->raw_config)['algorithm'];
            $devices[$id] = ['name' => $target->name, 'serial' => $target->serial_number, 'status' => $target->status,
                'blocker' => $this->blocker($full[$id]), 'scan' => $scan, 'unsaved' => 0];
        }

        $office = [];
        if (app(EmployeeEnrollment::class)->ready()) {
            foreach ($this->db()->table(EmployeeEnrollment::TABLE)->where('serial', EmployeeEnrollment::OFFICE_SERIAL)->where('state', 'received')
                ->whereNotNull('source_id')->get(['source_id', 'version_hash']) as $r) {
                $office[(int) $r->source_id] = trim((string) $r->version_hash);
            }
        }
        $officeId = Device::query()->where('serial_number', EmployeeEnrollment::OFFICE_SERIAL)->value('id');
        foreach ($this->db()->table('adms.employee_biometrics')->where('biometric_type', 'fingerprint')
            ->whereIntegerInRaw('device_id', array_filter([...$targets->keys()->all(), $officeId]))
            ->select(['id', 'employee_code', 'template_index', 'device_id', 'is_valid'])
            ->selectRaw(FingerprintReviewService::HASH_SQL.' AS digest, DATALENGTH(template_data) AS bytes')->orderBy('id')->get() as $r) {
            $key = trim((string) $r->employee_code).':'.$r->template_index;
            $hash = trim((string) $r->digest);
            $ok = ($r->is_valid === null || $r->is_valid) && $r->bytes > 0 && strlen($hash) === 64;
            if (! preg_match('/^\d{1,32}:\d$/D', $key)) {
                continue;
            }
            $device = (int) $r->device_id;
            if (! isset($devices[$device])) {
                // The office terminal is no branch. Only fingers enrolled there from the admin page may be distributed.
                if ($ok && ($office[(int) $r->id] ?? null) === $hash) {
                    $slots[$key]['sources'][] = ['id' => (int) $r->id, 'hash' => $hash, 'known' => true];
                    $slots[$key]['versions'][$hash] = true;
                }

                continue;
            }
            $slots[$key]['there'][$device] = true;
            $slots[$key]['stored'][$device] = true;
            $slots[$key]['versions'][$ok ? $hash : 'invalid'] = true;
            if ($ok) {
                $slots[$key]['sources'][] = ['id' => (int) $r->id, 'hash' => $hash, 'known' => $algorithm[$device] !== null];
            }
        }
        $saved = FingerprintReport::load();
        foreach ($saved['slots'] ?? [] as $key => $copies) {
            foreach ($copies as $device => $version) {
                if (isset($devices[$device])) {
                    $slots[$key]['there'][$device] = true;
                }
            }
        }
        foreach ($devices as $id => &$device) {
            foreach (($device['scan']['reported'] ?? []) + ($device['scan']['seen'] ?? []) as $key => $hash) {
                $slots[$key]['there'][$id] = true;
                $slots[$key]['versions'][$hash] = true;
                if (FingerprintScan::finished($device['scan']) && ! isset($slots[$key]['stored'][$id])) {
                    $device['unsaved']++;
                }
            }
        }
        unset($device);

        $ledger = $rejected = [];
        foreach ($this->rows()->orderBy('id')->get(['employee_code', 'finger_slot', 'target_device_id', 'state', 'last_result', 'version_hash', 'created_at']) as $r) {
            $key = $r->employee_code.':'.$r->finger_slot;
            $r->state === 'rejected' ? $rejected[$key][trim($r->version_hash)] = true : $ledger[$key][(int) $r->target_device_id][] = $r;
        }

        $people = [];
        $identities = $this->inventory->identities(array_map(fn ($key) => explode(':', (string) $key)[0], array_keys($slots)));
        foreach ($slots as $key => $slot) {
            [$code, $finger] = explode(':', (string) $key);
            $people[$code] ??= ['name' => $identities[$code]['directory'][0] ?? $identities[$code]['names'][0] ?? '',
                'reason' => FingerprintApproval::reason($code, $identities[$code] ?? []), 'slots' => []];
            $sources = $slot['sources'] ?? [];
            usort($sources, fn ($a, $b) => [$b['known'], $a['id']] <=> [$a['known'], $b['id']]);
            $source = $sources[0] ?? null;
            $reason = match (true) {
                $people[$code]['reason'] !== '' => $people[$code]['reason'],
                isset($slot['versions']['invalid']) => 'A stored copy is not valid',
                count($slot['versions'] ?? []) > 1 || FingerprintApproval::disputed($saved, (string) $key) => 'Different fingerprints under the same finger',
                $source === null => 'Not saved in the database yet',
                isset($rejected[$key][$source['hash']]) => 'Rejected',
                default => '',
            };
            $cells = [];
            foreach ($devices as $id => $device) {
                $cells[$id] = isset($slot['there'][$id]) ? ['present', null] : self::cell($ledger[$key][$id] ?? []);
            }
            $people[$code]['slots'][(int) $finger] = ['reason' => $reason, 'source' => $source['id'] ?? null, 'hash' => $source['hash'] ?? null, 'cells' => $cells];
        }
        ksort($people, SORT_NATURAL);
        foreach ($people as &$person) {
            ksort($person['slots']);
        }

        return compact('devices', 'people');
    }

    /** An open row that a poll of this terminal can still pick up. Approvals from before the switch never are. */
    private static function live(object $r): bool
    {
        return in_array($r->state, self::OPEN, true) && (str_starts_with((string) $r->last_result, 'http:')
            || (FingerprintHttpDelivery::notBefore() !== null && strtotime($r->created_at.' UTC') >= FingerprintHttpDelivery::notBefore()));
    }

    /** What the decisions so far say about one finger on one terminal. */
    private static function cell(array $rows): array
    {
        foreach ($rows as $r) {
            if (in_array($r->state, self::THERE, true)) {
                return ['present', null];
            }
        }
        foreach ($rows as $r) {
            if (self::live($r)) {
                return ['queued', null];
            }
        }
        $last = end($rows);
        if (! $last || in_array($last->state, self::OPEN, true) || $last->last_result === 'stopped') {
            return ['missing', null];
        }
        $note = FingerprintHttpDelivery::tag($last->last_result)['note'] ?? $last->last_result;

        return [$last->state === 'conflict' ? 'conflict' : 'failed', $note ? str_replace('_', ' ', (string) $note) : $last->state];
    }

    // ---- What would be sent ------------------------------------------------

    /**
     * Fingers that can be sent, as [source, hash, code, slot, [device ids]].
     * $only limits it to code => [device ids]; an explicit choice may also try a held copy again.
     */
    public function plan(array $snapshot, ?int $device = null, ?array $only = null): array
    {
        $states = $only === null ? self::SENDABLE : self::BY_HAND;
        $plan = [];
        foreach ($snapshot['people'] as $code => $person) {
            if ($only !== null && ! isset($only[$code])) {
                continue;
            }
            foreach ($person['slots'] as $finger => $slot) {
                if ($slot['reason'] !== '') {
                    continue;
                }
                $to = [];
                foreach ($slot['cells'] as $id => [$state]) {
                    if (in_array($state, $states, true) && $snapshot['devices'][$id]['blocker'] === null
                        && ($device === null || $id === $device) && ($only === null || in_array($id, $only[$code], true))) {
                        $to[] = $id;
                    }
                }
                if ($to) {
                    $plan[] = [$slot['source'], $slot['hash'], (string) $code, $finger, $to];
                }
            }
        }

        return $plan;
    }

    public static function copies(array $plan): int
    {
        return array_sum(array_map(fn ($p) => count($p[4]), $plan));
    }

    /** Ties an approval to exactly the list that was on the page. */
    public static function stamp(int $actor, array $plan): string
    {
        return FingerprintApproval::stamp($actor, 'fleet-sync', $plan);
    }

    // ---- Recording approvals. A long list is worked off in several requests. ----

    public function begin(array $plan, int $actor): string
    {
        $run = bin2hex(random_bytes(16));
        Cache::store('file')->put('fp-fleet-sync:'.$run, ['actor' => $actor, 'todo' => $plan, 'total' => count($plan), 'added' => 0, 'held' => 0], self::RUN_TTL);

        return $run;
    }

    /** Records approvals for at most $seconds. Returns the progress, or null when there is no such list. */
    public function proceed(string $run, int $actor, float $seconds): ?array
    {
        $cache = Cache::store('file');
        $key = 'fp-fleet-sync:'.$run;

        return $cache->lock($key.':lock', 120)->block(30, function () use ($cache, $key, $actor, $seconds) {
            $s = $cache->get($key);
            if (! $s || $s['actor'] !== $actor) {
                return null;
            }
            $until = microtime(true) + $seconds;
            while ($s['todo'] && microtime(true) < $until) {
                [$source, $hash, $code, $slot, $devices] = array_shift($s['todo']);
                foreach ($devices as $device) {
                    try {
                        $this->approve($source, $hash, $code, $slot, $device, $actor) ? $s['added']++ : $s['held']++;
                    } catch (ValidationException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                        $s['held']++;
                    }
                }
            }
            $cache->put($key, $s, self::RUN_TTL);

            return ['left' => count($s['todo'])] + $s;
        });
    }

    /** True when the finger is queued now; false when it is there already, on its way or in conflict. */
    private function approve(int $source, string $hash, string $code, int $slot, int $device, int $actor): bool
    {
        return $this->db()->transaction(function () use ($source, $hash, $code, $slot, $device, $actor) {
            // Same order as everywhere else: the fingerprint, then the terminal, then its jobs.
            EmployeeBiometric::query()->whereKey($source)->lockForUpdate()->firstOrFail(['id']);
            $target = Device::query()->whereKey($device)->lockForUpdate()->firstOrFail();
            if (! TerminalRegistry::allows((string) $target->serial_number, 'sync_out') || ! FingerprintHttpDelivery::delivers((string) $target->serial_number)) {
                throw ValidationException::withMessages(['sync' => 'The terminal may not receive fingerprints.']);
            }
            $rows = $this->rows()->where('target_device_id', $device)->where('employee_code', $code)->where('finger_slot', $slot)
                ->where('state', '<>', 'rejected')->orderBy('id')->lockForUpdate()->get();
            if ($rows->contains(fn ($r) => in_array($r->state, self::THERE, true) || self::live($r))) {
                return false;
            }
            $again = $rows->first(fn ($r) => (int) $r->source_biometric_id === $source && trim($r->version_hash) === $hash);
            // An older decision for this finger must not hold up the new one.
            $old = $rows->filter(fn ($r) => $r !== $again && in_array($r->state, [...self::OPEN, 'unknown'], true))->pluck('id')->all();
            if ($old) {
                $this->rows()->whereIn('id', $old)->update(['state' => 'stale', 'updated_at' => now('UTC')]);
            }
            if (! $again) {
                $added = $this->review->decide($source, $hash, 'approve', [$device], true, $actor, $code, null, false, self::MARK);
                $state = $this->rows()->where('source_biometric_id', $source)->where('version_hash', $hash)->where('target_device_id', $device)->value('state');

                return $added > 0 && in_array($state, self::OPEN, true);
            }
            $name = app(EmployeeEnrollment::class)->lookup($code);
            if (! $name || $name['issue'] !== '') {
                throw ValidationException::withMessages(['sync' => 'Resolve this employee first.']);
            }
            // The next attempt number keeps late replies of the previous run from being taken for this one.
            $tag = FingerprintHttpDelivery::tag($again->last_result);
            $this->rows()->where('id', $again->id)->update(['state' => 'pending_user', 'approved_by' => $actor, 'user_name' => $this->review->directoryName($code),
                'last_result' => $tag ? 'http:again:'.($tag['attempt'] % FingerprintHttpDelivery::MAX_ATTEMPTS + 1).':u:n' : self::MARK,
                'sent_at' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

            return true;
        }, 3);
    }

    /** Takes back approvals of this page that the terminal has not started. A started finger is finished. */
    public function stop(int $device, int $actor): int
    {
        $n = $this->rows()->where('target_device_id', $device)->where('last_result', self::MARK)->where('state', 'pending_user')
            ->update(['state' => 'stale', 'last_result' => 'stopped', 'updated_at' => now('UTC')]);
        if ($n) {
            TerminalRegistry::audit((string) Device::query()->whereKey($device)->value('serial_number'), 'fp_sync_stopped', "$n waiting copies", $actor);
        }

        return $n;
    }

    // ---- Reading the terminals ---------------------------------------------

    public static function readable(Device $device): bool
    {
        return config('zkteco.fingerprint_review_dispatch') && config('zkteco.fingerprint_review_serial_only')
            && $device->status === Device::STATUS_ACTIVE && TerminalRegistry::preview((string) $device->serial_number);
    }

    /** Asks the terminals for all their fingerprints. Returns the names of those that were asked. */
    public function collect(int $actor, ?int $only = null): array
    {
        $asked = [];
        foreach ($this->review->targets() as $device) {
            if (($only === null || (int) $device->id === $only) && self::readable($device) && $this->scan->start($device, $actor, true, true)) {
                $asked[] = $device->name;
            }
        }

        return $asked;
    }

    /**
     * Stores what the last reads brought and the database does not have. Nothing stored is replaced.
     * A serial number proves nothing, so an upload counts only from an address that also returned a fingerprint
     * this terminal is known to hold.
     */
    public function save(int $actor): array
    {
        $total = ['saved' => 0, 'changed' => 0, 'unrecognised' => 0];
        foreach ($this->review->targets() as $target) {
            $batches = $this->scan->staged($target);
            if (! $batches || ! TerminalRegistry::allows((string) $target->serial_number, 'fingerprints')) {
                continue;
            }
            $known = array_column($this->identity->known($target), 'id', 'slot');
            $trusted = $prints = $double = [];
            foreach ($batches as $batch) {
                foreach (array_intersect_key($batch['prints'], $known) as $key => $print) {
                    if ($batch['from'] === null || isset($trusted[$batch['from']])) {
                        break;
                    }
                    $stored = (string) EmployeeBiometric::query()->whereKey($known[$key])->value('template_data');
                    if (FingerprintHttpChannel::compare($print['template'], hash('sha256', $stored), $stored) !== 'differs') {
                        $trusted[$batch['from']] = true;
                    }
                }
            }
            foreach ($batches as $batch) {
                if ($batch['from'] === null || ! isset($trusted[$batch['from']])) {
                    $total['unrecognised'] += count($batch['prints']);

                    continue;
                }
                foreach ($batch['prints'] as $key => $print) {
                    $double[$key] = isset($prints[$key]);
                    $prints[$key] = $print;
                }
            }
            $prints = array_diff_key($prints, array_filter($double));
            $saved = $this->store((int) $target->id, $prints, $total['changed']);
            if ($saved) {
                TerminalRegistry::audit((string) $target->serial_number, 'fp_sync_saved', "$saved fingerprints", $actor);
            }
            $total['saved'] += $saved;
        }

        return $total;
    }

    private function store(int $device, array $prints, int &$changed): int
    {
        return $this->db()->transaction(function () use ($device, $prints, &$changed) {
            Device::query()->whereKey($device)->lockForUpdate()->firstOrFail(['id']);
            $stored = [];
            foreach (EmployeeBiometric::query()->where('device_id', $device)->where('biometric_type', EmployeeBiometric::TYPE_FINGERPRINT)
                ->get(['employee_code', 'template_index', 'template_data']) as $r) {
                $stored[$r->employee_code.':'.$r->template_index] = (string) $r->template_data;
            }
            $new = [];
            foreach ($prints as $key => $print) {
                if (isset($stored[$key])) {
                    $changed += (int) ($stored[$key] !== $print['template']);

                    continue;
                }
                [$code, $slot] = explode(':', (string) $key);
                $new[$code][$slot] = $print;
            }
            $people = collect(array_keys($new))->map(strval(...))->chunk(500)
                ->flatMap(fn ($codes) => Employee::query()->whereIn('employee_id', $codes->all())->get(['id', 'employee_id']))->pluck('id', 'employee_id');
            $rows = [];
            foreach ($new as $code => $slots) {
                foreach ($slots as $slot => $print) {
                    $rows[] = ['device_id' => $device, 'employee_id' => $people[$code] ?? null, 'employee_code' => (string) $code,
                        'biometric_type' => EmployeeBiometric::TYPE_FINGERPRINT, 'template_index' => (string) $slot, 'is_valid' => true,
                        'data_size' => $print['size'] ?? strlen($print['template']), 'template_data' => $print['template'],
                        'sync_key' => EmployeeBiometric::syncKey($device, (string) $code, EmployeeBiometric::TYPE_FINGERPRINT, (string) $slot),
                        'raw_payload' => json_encode($print['raw'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => now(), 'updated_at' => now()];
                }
            }
            // SQL Server limits each statement to 2100 parameters.
            foreach (array_chunk($rows, 100) as $chunk) {
                EmployeeBiometric::query()->insert($chunk);
            }

            return count($rows);
        }, 3);
    }
}
