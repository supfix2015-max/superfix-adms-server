<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FingerprintReviewService
{
    public const TABLE = 'adms.fingerprint_sync_reviews';
    // Separate from ordinary queue IDs, legacy time Unix IDs and ATTLOG replay IDs.
    private const WIRE_BASE = 1200000000;
    private const WIRE_END = 1300000000;
    public const HASH_SQL = "CONVERT(varchar(64), HASHBYTES('SHA2_256', CONVERT(varchar(max), template_data)), 2)";

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    public function ready(): bool
    {
        return $this->db()->selectOne("SELECT OBJECT_ID(N'adms.fingerprint_sync_reviews', N'U') AS object_id")?->object_id !== null;
    }

    private function rows()
    {
        return $this->db()->table(self::TABLE);
    }

    public function targets()
    {
        $serials = DB::connection('legacy_sqlsrv')->table('dbo.Device')
            ->whereNotNull('DeviceSerialNumber')->distinct()->pluck('DeviceSerialNumber')->all();
        return Device::query()->whereIn('serial_number', $serials)
            ->whereIn('status', [Device::STATUS_ACTIVE, Device::STATUS_OFFLINE])
            ->orderBy('name')->get(['id','name','serial_number','status','last_seen','last_heartbeat']);
    }

    private function registered(Device $device): bool
    {
        return ! $device->trashed()
            && in_array($device->status, [Device::STATUS_ACTIVE, Device::STATUS_OFFLINE], true)
            && $device->serial_number
            && DB::connection('legacy_sqlsrv')->table('dbo.Device')
                ->where('DeviceSerialNumber', $device->serial_number)->exists();
    }

    private function version(EmployeeBiometric $row): string
    {
        return strtoupper(hash('sha256', (string) $row->template_data));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['fingerprint_review' => $message]);
    }

    private function employeeName(string $code): string
    {
        $matches = DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber', $code)
            ->limit(2)->get(['BadgeNumber','NAME']);
        if ($matches->count() !== 1 || trim((string) $matches->first()->BadgeNumber) !== $code) {
            $this->invalid('Employee badge is missing or ambiguous in the original HR directory.');
        }
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $matches->first()->NAME) ?? '');
        if ($name === '' || mb_strlen($name) > 160) {
            $this->invalid('Employee name is missing or invalid in the original HR directory.');
        }
        return $name;
    }

    public function directoryName(string $code): string
    {
        return $this->employeeName($code);
    }

    private function validTemplate(EmployeeBiometric $row): bool
    {
        $data = (string) $row->template_data;
        return $row->biometric_type === EmployeeBiometric::TYPE_FINGERPRINT
            && $row->is_valid !== false
            && preg_match('/^\d{1,32}$/D', (string) $row->employee_code) === 1
            && preg_match('/^[0-9]$/D', (string) $row->template_index) === 1
            && $data !== '' && strlen($data) <= 65536
            && preg_match('/^[A-Za-z0-9+\/=]+$/D', $data) === 1
            && base64_decode($data, true) !== false;
    }

    private function sourceFingerprintMatches(EmployeeBiometric $row, bool $verifiedLink = false): bool
    {
        if (FingerprintApproval::excluded((string)$row->employee_code)) return false;
        if (!$verifiedLink && app(DeviceEmployeeRegistrationService::class)->blocked((string)$row->employee_code,(int)$row->device_id)) return false;
        if (! $row->employee_id) return true; // HR directory must still match exactly.
        $employee = Employee::query()->find($row->employee_id);
        if (! $employee || ! Employee::isSyncEligibleStatus($employee->status)
            || (string) $employee->employee_id !== (string) $row->employee_code) return false;
        foreach ([$employee->sync_uid, $employee->uid] as $pin) {
            if ($pin !== null && $pin !== '' && (string) $pin !== (string) $row->employee_code) return false;
        }
        return true;
    }

    /** The office terminal is not in the original roster. A finger enrolled there from the admin page may still be distributed. */
    private function sourceAllowed(Device $source, int $biometric, string $hash): bool
    {
        return $this->registered($source) || ($source->serial_number===EmployeeEnrollment::OFFICE_SERIAL && !$source->trashed()
            && $this->db()->table(EmployeeEnrollment::TABLE)->where('source_id',$biometric)->where('version_hash',$hash)
                ->where('device_id',$source->id)->where('state','received')->exists());
    }

    private function existingState(EmployeeBiometric $row, int $targetId, string $hash): ?string
    {
        $existing = EmployeeBiometric::query()->where('device_id', $targetId)
            ->where('employee_code', $row->employee_code)
            ->where('biometric_type', EmployeeBiometric::TYPE_FINGERPRINT)
            ->where('template_index', $row->template_index)->get(['id','template_data','is_valid']);
        if ($existing->isEmpty()) return null;
        foreach ($existing as $item) {
            if ($item->is_valid === false || ! hash_equals($hash, $this->version($item))) return 'conflict';
        }
        return 'already_present';
    }

    private function algorithmMismatch(Device $source, Device $target): bool
    {
        $compat = app(BiometricSyncService::class)->validateDeviceCompatibility($source, $target);
        foreach ($compat['warnings'] ?? [] as $warning) {
            if (str_starts_with($warning, 'Fingerprint algorithm mismatch')) return true;
        }
        return false;
    }

    public function decide(int $sourceId, string $hash, string $action, array $targetIds, bool $createUser, int $actor, ?string $expectedBadge=null, ?string $fleetName=null, bool $enrollment=false, ?string $mark=null): int
    {
        if (! $this->ready()) $this->invalid('Fingerprint review storage must be provisioned first.');
        return $this->db()->transaction(function () use ($sourceId, $hash, $action, $targetIds, $createUser, $actor, $expectedBadge, $fleetName,$enrollment,$mark) {
            $row = EmployeeBiometric::query()->whereKey($sourceId)->lockForUpdate()->firstOrFail();
            if ($row->biometric_type !== EmployeeBiometric::TYPE_FINGERPRINT
                || ! hash_equals($this->version($row), $hash)) $this->invalid('Template changed. Refresh and review the new version.');
            $base = [
                'source_biometric_id' => $row->id, 'version_hash' => $hash,
                'source_device_id' => $row->device_id, 'employee_code' => $row->employee_code,
                'finger_slot' => (int) $row->template_index, 'approved_by' => $actor,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ];
            $prior = $this->rows()->where('source_biometric_id', $row->id)->where('version_hash', $hash)->get();
            if ($action === 'reject') {
                if ($prior->isNotEmpty()) $this->invalid('This version already has a recorded decision.');
                if (! preg_match('/^[0-9]$/D', (string) $row->template_index)) $this->invalid('Cannot record an invalid finger slot.');
                $this->rows()->insert($base + ['target_device_id'=>0,'target_serial'=>'','user_name'=>'','state'=>'rejected']);
                return 1;
            }
            if ($prior->contains(fn ($r) => $r->state === 'rejected')) $this->invalid('This version was rejected.');
            $original=(string)$row->employee_code;
            $identities=app(FingerprintIdentityService::class);
            $link=$identities->linkFor($row,$hash);
            if (! $this->validTemplate($row) || ! $this->sourceFingerprintMatches($row,$link!==null)) {
                $this->invalid('Fingerprint or employee identity is invalid. Verify enrollment and the HR directory.');
            }
            if ($link) {
                if ($expectedBadge===null) $this->invalid('Review the linked badge under New Fingerprints before approving.');
                $row=$identities->forDelivery($row,$link);
                if (!$this->sourceFingerprintMatches($row)) $this->invalid('Linked employee is blocked or ineligible.');
                $base['employee_code']=$row->employee_code;
            }
            if ($expectedBadge!==null && $expectedBadge!==(string)$row->employee_code) {
                $this->invalid('Employee assignment changed. Refresh the page.');
            }
            $name = $this->employeeName((string) $row->employee_code);
            if ($this->heldForReview($row,$original,$hash)) {
                $this->invalid('Identity, exclusion, rejection or template conflict requires review.');
            }
            if ($fleetName!==null && ($name!==$fleetName || $createUser || $link)) $this->invalid('Employee changed during fleet review.');
            $source = Device::query()->find($row->device_id);
            if (! $source || ! $this->sourceAllowed($source,(int)$sourceId,$hash)) $this->invalid('The source device is not in the authorized original roster.');
            $targets = $this->targets()->keyBy('id');
            $added = 0;
            foreach (array_unique($targetIds) as $id) {
                $id = (int) $id;
                $target = $targets->has($id) ? Device::query()->whereKey($id)->lockForUpdate()->first() : null;
                if (! $target || $id === (int) $source->id) $this->invalid('Select only registered target devices other than the source.');
                if (!TerminalRegistry::allows($target->serial_number,'sync_out')) continue;
                if ($prior->contains(fn ($r) => (int) $r->target_device_id === $id)) continue;
                if (app(DeviceEmployeeRegistrationService::class)->blocked((string)$row->employee_code,$id)) {
                    $this->invalid('Target device has an unresolved employee registration conflict.');
                }
                $state = $this->existingState($row, $id, $hash);
                if ($state === null) {
                    // A different source may have queued the same employee/slot.
                    // Do not permit two versions to overwrite one another.
                    $other = $this->rows()->where('target_device_id',$id)
                        ->where('employee_code',$row->employee_code)->where('finger_slot',(int)$row->template_index)
                        ->whereIn('state',['pending_user','sent_user','pending_fp','sent_fp','done','already_present','unknown'])
                        ->orderBy('id')->get(['version_hash','state']);
                    if ($other->contains(fn ($r)=>! hash_equals(trim($r->version_hash),$hash))) $state = 'conflict';
                    elseif ($other->contains(fn ($r)=>in_array($r->state,['done','already_present'],true))) $state = 'already_present';
                    elseif ($other->isNotEmpty()) $state = 'conflict';
                }
                if ($state === null && $this->algorithmMismatch($source, $target)) $state = 'conflict';
                $this->rows()->insert($base + [
                    'target_device_id'=>$id,'target_serial'=>$target->serial_number,'user_name'=>$name,
                    'state'=>$state ?? ($createUser ? 'pending_user' : 'pending_fp'),
                    'last_result'=>$state === 'conflict' ? 'known_slot_or_algorithm_conflict' : $mark ?? ($enrollment ? 'enrollment' : ($fleetName!==null ? 'fleet_review' : null)),
                ]);
                $added++;
            }
            return $added;
        }, 3);
    }

    public function authorized(Request $request, Device $device, bool $tokenVerified): bool
    {
        return $this->authorizationMode($request, $device, $tokenVerified) !== null;
    }

    public function authorizationMode(Request $request, Device $device, bool $tokenVerified, ?string &$denialReason = null, bool $enrollment=false): ?string
    {
        $denialReason = null;
        if ($enrollment ? !EmployeeEnrollment::enabled($device) : !config('zkteco.fingerprint_review_dispatch', false)) {
            $denialReason = 'dispatch_disabled';
            return null;
        }
        if ($tokenVerified) return 'token';

        // Keep the independently verified IP mode. Never bind identity to the shared proxy.
        $mapping = (array) config('zkteco.fingerprint_review_trusted_sources', []);
        $expected = $mapping[(string) $device->serial_number] ?? null;
        $proxies = (array) config('zkteco.fingerprint_review_trusted_proxies', []);
        if (is_string($expected) && filter_var($expected,FILTER_VALIDATE_IP) !== false
            && !in_array($expected,$proxies,true) && !in_array($expected,['127.0.0.1','::1','0.0.0.0','::'],true)) {
            $ip = self::verifiedSourceIp((string)$request->server('REMOTE_ADDR'), (string)$request->header('X-Forwarded-For',''), $proxies);
            if ($ip !== null && hash_equals($expected,$ip)) return 'verified_ip';
        }

        if ($enrollment) return null;
        // An explicit IP binding must not silently degrade to serial-only.
        if (array_key_exists((string)$device->serial_number,$mapping)) {
            $denialReason = 'trusted_source_mismatch';
            return null;
        }
        if (!config('zkteco.fingerprint_review_serial_only',false)) {
            $denialReason = 'serial_only_disabled';
            return null;
        }
        if (!$this->serialOnlyRequestMatches($request,$device,$denialReason)) return null;
        try {
            if ($this->registered($device)) return 'serial_only_unverified';
            $denialReason = 'terminal_not_registered';
            return null;
        } catch (\Illuminate\Database\QueryException $e) {
            $denialReason = 'registration_lookup_failed';
            return null;
        }
    }

    private function serialOnlyRequestMatches(Request $request, Device $device, ?string &$denialReason = null): bool
    {
        // This is a narrowly scoped risk-accepted compatibility exception, not authentication.
        // No arbitrary queued commands, no auto employee registrations, no unknown serials.
        if (strcasecmp($request->getHost(),'at1.superfix.ae') !== 0) {
            $denialReason = 'unexpected_host';
            return false;
        }
        $path = trim($request->path(),'/');
        if (!in_array($path,['iclock/getrequest','iclock/devicecmd'],true)) {
            $denialReason = 'unexpected_path';
            return false;
        }
        $query = $request->query();
        $serial = $query['SN'] ?? $query['sn'] ?? null;
        $expected = (string)$device->serial_number;
        $tokenKey = (string)config('zkteco.token_query_key','token');
        if (array_key_exists($tokenKey,$query) || $request->headers->has('X-Device-Token')
            || $request->headers->has('Authorization')) {
            $denialReason = 'unverified_credentials_present';
            return false;
        }
        if ($expected === '' || !is_string($serial) || !hash_equals($expected,$serial)) {
            $denialReason = 'query_serial_missing_or_mismatch';
            return false;
        }
        if (isset($query['SN'],$query['sn']) && $query['SN']!==$query['sn']) {
            $denialReason = 'conflicting_query_serials';
            return false;
        }
        if (!TerminalRegistry::preview($expected)) {
            $denialReason = 'serial_not_allowlisted';
            return false;
        }
        return true;
    }

    public static function verifiedSourceIp(string $remote, string $forwarded, array $proxies): ?string
    {
        if (filter_var($remote,FILTER_VALIDATE_IP) === false) return null;
        if (! in_array($remote,$proxies,true)) {
            // Ignore attacker-provided forwarded headers on direct requests.
            return $remote;
        }
        // Explicitly trusted proxies must append/sanitize client IP. Walk
        // right-to-left; never believe an arbitrary leftmost forwarded value.
        $chain = array_map('trim',explode(',',$forwarded));
        if (count($chain) > 16) return null;
        foreach (array_reverse($chain) as $hop) {
            if (filter_var($hop,FILTER_VALIDATE_IP) === false) return null;
            if (! in_array($hop,$proxies,true)) return $hop;
        }
        return null;
    }

    public static function isLegacyFingerprintPush(\App\Models\DeviceCommand $command): bool
    {
        $type = strtolower(trim((string) ($command->parameters['biometric_type'] ?? '')));
        if ($command->command === 'SYNC_BIOMETRICS' && ! in_array($type,['face','photo'],true)) return true;
        return preg_match('/\bDATA\s+UPDATE\s+FINGERTMP\b/i', (string)$command->command.' '.(string)$command->command_payload) === 1;
    }

    public static function wireId(array $record): ?int
    {
        $raw = trim((string) ($record['ID'] ?? $record['CmdID'] ?? $record['id'] ?? ''));
        if (! ctype_digit($raw)) return null;
        $id = (int) $raw;
        return $id > self::WIRE_BASE && $id < self::WIRE_END ? $id : null;
    }

    private function setState(int $id, string $state, ?string $result = null, bool $sent = false): void
    {
        $this->rows()->where('id',$id)->update([
            'state'=>$state,'last_result'=>$result,'updated_at'=>now('UTC'),
            'sent_at'=>$sent ? now('UTC') : null,
        ]);
    }

    private function heldForReview(EmployeeBiometric $row,string $original,string $hash,array $apart=[]): bool
    {
        $code=(string)$row->employee_code;
        $slot=(string)$row->template_index;
        $report=FingerprintReport::load();
        $ids=app(FingerprintInventory::class)->identities([$code,$original]);
        if (FingerprintApproval::reason($code,$ids[$code] ?? [])!=='' || FingerprintApproval::excluded($original)
            || !empty($ids[$original]['blocked']) || !empty($ids[$original]['conflict'])) return true;
        foreach (array_unique([$original,$code]) as $badge) {
            if (FingerprintApproval::disputed($report,$badge.':'.$slot)) return true;
        }
        if ($this->rows()->whereIn('employee_code',[$code,$original])->where('finger_slot',(int)$slot)
            ->where('version_hash',$hash)->where('state','rejected')->exists()) return true;
        return EmployeeBiometric::query()->whereIn('employee_code',[$code,$original])
            ->where('template_index',$slot)->where('biometric_type','fingerprint')
            ->whereIn('device_id',array_diff($this->targets()->pluck('id')->all(),$apart))
            ->where(fn($q)=>$q->where('is_valid',0)->orWhereNull('template_data')
                ->orWhereRaw(self::HASH_SQL.' <> ?',[$hash]))->exists();
    }

    private function officeTestSource(Device $source,EmployeeBiometric $row,?string $ref=null): bool
    {
        return $source->serial_number===EmployeeEnrollment::OFFICE_SERIAL
            && $source->status===Device::STATUS_ACTIVE && OfficeDelivery::lab($row)
            && TerminalRegistry::allows($source->serial_number,'fingerprints')
            && app(OfficeFingerprintInbox::class)->approved((int)$row->id,$this->version($row),$ref)
            && EmployeeBiometric::query()->where('employee_code',OfficeDelivery::PIN)
                ->where('biometric_type','fingerprint')->where('template_index',2)->count()===1;
    }

    public function queueHiliTest(int $id,string $ref,int $actor): void
    {
        if ($actor<1 || !$this->ready()) $this->invalid('Delivery unavailable.');
        $this->db()->transaction(function () use ($id,$ref,$actor) {
            $targets=Device::query()->where('serial_number',OfficeDelivery::HILI)->lockForUpdate()->limit(2)->get();
            if ($targets->count()!==1 || !$this->registered($target=$targets->first())) $this->invalid('Check Hili registration.');
            if ($reason=OfficeDelivery::blocker($target)) $this->invalid($reason);
            $row=EmployeeBiometric::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $source=Device::query()->find($row->device_id);
            if (!$source || !$this->officeTestSource($source,$row,$ref) || !$this->validTemplate($row)
                || !$this->sourceFingerprintMatches($row) || $this->algorithmMismatch($source,$target)
                || app(DeviceEmployeeRegistrationService::class)->blocked(OfficeDelivery::PIN,(int)$target->id)
                || $this->rows()->where('employee_code',OfficeDelivery::PIN)->exists()
                || $this->rows()->where('target_device_id',$target->id)->whereIn('state',['pending_user','pending_fp','sent_user','sent_fp'])->exists())
                $this->invalid('Check source approval, previous requests, conflicts and active deliveries.');
            $this->rows()->insert([
                'source_biometric_id'=>$id,'version_hash'=>$this->version($row),'source_device_id'=>$source->id,
                'employee_code'=>OfficeDelivery::PIN,'finger_slot'=>2,'approved_by'=>$actor,
                'created_at'=>now('UTC'),'updated_at'=>now('UTC'),'target_device_id'=>$target->id,
                'target_serial'=>OfficeDelivery::HILI,'user_name'=>'TEST','state'=>'pending_user','last_result'=>OfficeDelivery::MARK,
            ]);
        },3);
    }

    public function next(Device $device, ?string $mode=null, bool $secure=false, ?int $http=null, ?\Closure $send=null): ?array
    {
        if ($device->serial_number===OfficeDelivery::HILI) OfficeDelivery::notePoll($device,$mode,$secure);
        // A serial-only poll can request an isolated preview, never take delivery.
        // $http is one job id, passed only by FingerprintHttpDelivery after its own channel checks.
        if (($http===null && !FingerprintScan::trusted($mode)) || !$this->ready() || !$this->registered($device)) return null;
        if (!TerminalRegistry::allows($device->serial_number,'sync_out')) return null;
        return $this->db()->transaction(function () use ($device,$secure,$http,$send) {
            // Serialize polls for one target; do not duplicate an in-flight command.
            $locked = Device::query()->whereKey($device->id)->lockForUpdate()->first();
            if (! $locked || $locked->serial_number !== $device->serial_number) return null;
            $queue = $this->rows()->where('target_device_id',$device->id)->where('target_serial',$device->serial_number);
            // The two delivery paths never pick up each other's jobs.
            $own = $http!==null
                ? static fn ($q) => $q->where('id',$http)->where('last_result','like','http:%')
                : static fn ($q) => $q->whereNull('last_result')->orWhere(fn ($q) => $q->where('last_result','not like','http:%')
                    ->where('last_result','<>',FingerprintFleetSync::MARK)); // needs the proof of absence that only the HTTP path collects
            if ($http===null) {
                (clone $queue)->where($own)->whereIn('state',['sent_user','sent_fp'])->where('sent_at','<',now('UTC')->subMinutes(5))
                    ->update(['state'=>'unknown','last_result'=>'ack_timeout_no_retry','updated_at'=>now('UTC')]);
                // Closes an HTTP job left open when that path is switched off.
                (clone $queue)->whereIn('state',['sent_user','sent_fp'])->where('sent_at','<',now('UTC')->subMinutes(15))
                    ->update(['state'=>'unknown','last_result'=>'ack_timeout_no_retry','updated_at'=>now('UTC')]);
            }
            if ((clone $queue)->whereIn('state',['sent_user','sent_fp'])->exists()) return null;
            $job = (clone $queue)->where($own)->whereIn('state',['pending_user','pending_fp'])->orderBy('id')->lockForUpdate()->first();
            if (! $job) return null;
            $enrollment=$job->last_result==='enrollment';
            if ($enrollment && (!$secure || !EmployeeEnrollment::enabled($device))) return null;
            $lab=$job->last_result===OfficeDelivery::MARK;
            if ($lab && (!$secure || !OfficeDelivery::target($locked)
                || strtotime($job->created_at.' UTC')<time()-300 || OfficeDelivery::blocker($locked,true)!==null)) {
                $this->setState($job->id,'stale','office_test_conditions_changed');
                return null;
            }
            $row = EmployeeBiometric::query()->whereKey($job->source_biometric_id)->lockForUpdate()->first();
            $original=(string)$row?->employee_code;
            if ($row && (string)$row->employee_code!==(string)$job->employee_code) {
                $identities=app(FingerprintIdentityService::class);
                $link=$identities->linkFor($row,trim($job->version_hash));
                if (!$link || !$this->sourceFingerprintMatches($row,true)) {
                    $this->setState($job->id,'stale','identity_link_missing');
                    return null;
                }
                try { $row=$identities->forDelivery($row,$link); }
                catch (ValidationException) {
                    $this->setState($job->id,'stale','identity_link_changed');
                    return null;
                }
            }
            if (! $row || ! $this->validTemplate($row) || ! $this->sourceFingerprintMatches($row)
                || ! hash_equals(trim($job->version_hash), $this->version($row))
                || (int) $row->device_id !== (int) $job->source_device_id
                || (string) $row->employee_code !== (string) $job->employee_code
                || (int) $row->template_index !== (int) $job->finger_slot) {
                $this->setState($job->id,'stale','source_version_or_identity_changed');
                return null;
            }
            $source = Device::query()->find($row->device_id);
            if (!$source || ($lab ? ($original!==OfficeDelivery::PIN || !$this->officeTestSource($source,$row)) : !$this->sourceAllowed($source,(int)$job->source_biometric_id,trim($job->version_hash)))) {
                $this->setState($job->id,'stale','source_not_registered');
                return null;
            }
            if (app(DeviceEmployeeRegistrationService::class)->blocked((string)$row->employee_code,(int)$device->id)) {
                $this->setState($job->id,'conflict','employee_registration_conflict');
                return null;
            }
            // Another branch that turned out to hold something else is reported there; it does not stop the others.
            $apart=$http===null ? [] : $this->rows()->where('source_biometric_id',$job->source_biometric_id)->where('version_hash',$job->version_hash)
                ->where('target_device_id','<>',$job->target_device_id)->whereIn('state',['conflict','unknown'])->pluck('target_device_id')->all();
            if (!$lab && $this->heldForReview($row,$original,trim($job->version_hash),$apart)) {
                $this->setState($job->id,'conflict','identity_or_version_changed');
                return null;
            }
            if ($this->algorithmMismatch($source,$device)) {
                $this->setState($job->id,'conflict','algorithm_mismatch');
                return null;
            }
            $state = $this->existingState($row,(int)$device->id,trim($job->version_hash));
            if ($state === null) {
                $prior = $this->rows()->where('target_device_id',$device->id)->where('id','<',$job->id)
                    ->where('employee_code',$job->employee_code)->where('finger_slot',$job->finger_slot)
                    ->whereIn('state',['sent_fp','done','already_present','unknown'])->get(['version_hash','state']);
                if ($prior->contains(fn ($r)=>! hash_equals(trim($r->version_hash),trim($job->version_hash)))) $state = 'conflict';
                elseif ($prior->contains(fn ($r)=>in_array($r->state,['done','already_present'],true))) $state = 'already_present';
                elseif ($prior->isNotEmpty()) $state = 'conflict';
            }
            if ($state !== null) {
                $this->setState($job->id,$state);
                return null;
            }
            // Recheck the immutable badge/name against the original directory.
            try { $currentName = $lab ? 'TEST' : $this->employeeName($job->employee_code); }
            catch (ValidationException) {
                $this->setState($job->id,'stale','employee_directory_changed');
                return null;
            }
            if ($currentName !== $job->user_name) {
                $this->setState($job->id,'stale','employee_name_changed');
                return null;
            }
            if ($http!==null) return ['payload'=>$send ? $send($job,$row,$source,$device) : null];
            $isUser = $job->state === 'pending_user';
            $wire = self::WIRE_BASE + 2*(int)$job->id + ($isUser ? 0 : 1);
            if ($isUser) {
                // Explicitly opted-in user precondition, no password/card data.
                $payload = "C:$wire:DATA UPDATE USERINFO PIN={$job->employee_code}\tName={$job->user_name}\tPri=0";
            } else {
                $size = (int) ($row->data_size ?: strlen((string)$row->template_data));
                if ($size < 1 || $size > 65536) {
                    $this->setState($job->id,'failed','invalid_template_size');
                    return null;
                }
                $payload = "C:$wire:DATA UPDATE FINGERTMP PIN={$job->employee_code}\tFID={$job->finger_slot}\tSize=$size\tValid=1\tTMP={$row->template_data}";
            }
            $this->setState($job->id,$isUser?'sent_user':'sent_fp',($lab || $enrollment)?$job->last_result:null,true);
            return ['id'=>$wire,'kind'=>$isUser?'USERINFO':'FINGERTMP','payload'=>$payload];
        }, 3);
    }

    public function acknowledge(Device $device, array $record, bool $secure=false): bool
    {
        $wire = self::wireId($record);
        if ($wire === null || ! $this->ready() || ! $this->registered($device)) return false;
        $offset = $wire - self::WIRE_BASE;
        $id = intdiv($offset,2);
        $isUser = $offset % 2 === 0;
        return $this->db()->transaction(function () use ($device,$id,$isUser,$record,$secure) {
            $job = $this->rows()->where('id',$id)->where('target_device_id',$device->id)
                ->where('target_serial',$device->serial_number)->lockForUpdate()->first();
            if (! $job) return false;
            $enrollment=$job->last_result==='enrollment';
            if ($enrollment && (!$secure || !EmployeeEnrollment::enabled($device))) return false;
            $lab=$job->last_result===OfficeDelivery::MARK;
            if ($lab && (!$secure || !OfficeDelivery::target($device))) return false;
            if ($job->state !== ($isUser?'sent_user':'sent_fp')) return true; // duplicate or late ACK; no mutation
            $returnCode = trim((string) ($record['Return'] ?? ''));
            if ($returnCode === '0') $this->setState($id,$isUser?'pending_fp':'done',($lab || $enrollment) && $isUser?$job->last_result:'device_ack_0');
            else $this->setState($id,'failed','device_rejected_or_unrecognized_ack');
            return true;
        });
    }
}
