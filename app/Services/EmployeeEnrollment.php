<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EmployeeEnrollment
{
    const TABLE='adms.employee_enrollments';

    public function __construct(private FingerprintReviewService $review,private FingerprintInventory $inventory) {}

    private function db() { return DB::connection('sqlsrv'); }
    public function jobs() { return $this->db()->table(self::TABLE); }

    public function ready(): bool
    {
        return (bool)$this->db()->selectOne("SELECT OBJECT_ID(N'adms.employee_enrollments',N'U') AS oid")?->oid;
    }

    // This identifier only makes the office terminal visible. It grants no permissions.
    public const OFFICE_SERIAL = 'BZD5261200843';

    public function sources($branches)
    {
        $sources = $branches->keyBy('id');
        $office = Device::query()->where('serial_number', self::OFFICE_SERIAL)
            ->whereIn('status', [Device::STATUS_ACTIVE, Device::STATUS_OFFLINE])
            ->limit(2)->get(['id','name','serial_number','status','last_seen','last_heartbeat','raw_config']);
        if ($office->count() === 1 && $office->first()->serial_number === self::OFFICE_SERIAL) {
            $terminal = $office->first();
            $sources->put($terminal->id, $terminal);
        }
        return $sources;
    }

    public static function enabled(Device $device): bool
    {
        return config('zkteco.enrollment_dispatch',false)
            && in_array($device->serial_number,config('zkteco.enrollment_serials',[]),true)
            && TerminalRegistry::allows($device->serial_number,'enrollment');
    }

    public static function secure(Request $request): bool
    {
        return EnrollmentProtocol::protectedTransport($request->isSecure(),(string)$request->server('REMOTE_ADDR'),
            (string)$request->header('X-Forwarded-Proto'),config('zkteco.fingerprint_review_trusted_proxies',[]));
    }

    public function authorized(Request $request,Device $device,bool $token): bool
    {
        if (!self::enabled($device) || !self::secure($request)) return false;
        $reason=null;
        return FingerprintScan::trusted($this->review->authorizationMode($request,$device,$token,$reason,true));
    }

    private function key(Device $d): string { return 'enroll-auth:'.$d->id.':'.hash('sha256',$d->serial_number); }

    public function online(Device $d): bool
    {
        return self::enabled($d) && $d->status===Device::STATUS_ACTIVE && Cache::store('file')->has($this->key($d));
    }

    private function check(bool $ok,string $message): void
    {
        if (!$ok) throw ValidationException::withMessages(['enrollment'=>$message]);
    }

    private function active(Device $d)
    {
        return $this->jobs()->where('device_id',$d->id)->where('serial',$d->serial_number)
            ->whereIn('state',EnrollmentProtocol::ACTIVE)->where('created_epoch','>',time()-EnrollmentProtocol::TTL);
    }

    private function vacant(string $code,?int $finger=null): bool
    {
        $records=EmployeeBiometric::query()->where('employee_code',$code)->where('biometric_type','fingerprint');
        if ($finger!==null) $records->where('template_index',(string)$finger);
        if ($records->exists()) return false;
        foreach (FingerprintReport::load()['slots'] ?? [] as $key=>$copies) {
            if ($finger===null ? str_starts_with($key,$code.':') : $key===$code.':'.$finger) return false;
        }
        return true;
    }

    private function employee(string $code)
    {
        return Employee::withTrashed()->where(fn($q)=>$q->where('employee_id',$code)
            ->orWhere('uid',$code)->orWhere('sync_uid',$code));
    }

    private function matches(object $job): bool
    {
        $rows=$this->employee($job->badge)->get();
        $e=$rows->first();
        $id=$this->inventory->identities([$job->badge])[$job->badge] ?? [];
        return count($rows)===1 && !$e->trashed() && (string)$e->employee_id===$job->badge
            && Employee::isSyncEligibleStatus($e->status)
            && (string)$e->uid===$job->badge && (string)$e->sync_uid===$job->badge
            && DeviceEmployeeRegistrationService::sameName($e->name,$job->employee_name)
            && FingerprintApproval::reason($job->badge,$id)===''
            && DeviceEmployeeRegistrationService::sameName($id['directory'][0],$job->employee_name);
    }

    public function officePinFree(string $pin): bool
    {
        return in_array($pin,OfficeEnrollmentTest::CANDIDATES,true)
            && !$this->employee($pin)->exists()
            && !DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber',$pin)->exists()
            && !$this->jobs()->where('badge',$pin)->exists()
            && $this->vacant($pin);
    }

    public function officeTestBlocker(Device $d,string $pin): ?string
    {
        return match (true) {
            $d->serial_number!==self::OFFICE_SERIAL => 'Wrong terminal.',
            $d->status!==Device::STATUS_ACTIVE => 'The office scanner is offline.',
            self::enabled($d) => 'Normal enrollment is enabled. The office test is unavailable.',
            !TerminalRegistry::allows(self::OFFICE_SERIAL,'enrollment') => 'Office enrollment permission is off.',
            !TerminalRegistry::allows(self::OFFICE_SERIAL,'fingerprints') => 'Office fingerprint reception is paused.',
            !$this->ready() || !$this->review->ready() => 'Enrollment or review tables are unavailable.',
            $this->active($d)->exists() => 'An enrollment is still active.',
            $this->busy($d) => 'Office scanner busy. Check roster preview, fingerprint scans and outstanding deliveries.',
            !$this->officePinFree($pin) => 'The selected test number is no longer available. Refresh and verify the new number on the scanner.',
            default => null,
        };
    }

    private function busy(Device $d): bool
    {
        $s=app(FingerprintScan::class)->state($d);
        $r=app(DeviceRosterPreviewService::class)->state($d->serial_number);
        return ($r && $r['status']!=='closed') || FingerprintScan::windowOpen($s)
            || ($s && (!$s['sent'] || time()-max($s['sent'],$s['last'])<120))
            || $this->db()->table(FingerprintReviewService::TABLE)->where('target_device_id',$d->id)
                ->whereIn('state',['sent_fp','sent_user'])->exists();
    }

    public function start(Device $d,string $code,string $name,int $finger,int $actor,?int $resume=null): int
    {
        $this->check($this->online($d),'Wait for a verified HTTPS poll from the chosen terminal.');
        $this->check(!FingerprintApproval::excluded($code),'This badge is excluded.');
        return Cache::store('file')->lock('office-register:'.$code,90)->block(5,function () use ($d,$code,$name,$finger,$actor,$resume) {
            $id=$this->db()->transaction(function () use ($d,$code,$name,$finger,$actor,$resume) {
                Device::query()->whereKey($d->id)->lockForUpdate()->firstOrFail();
                $this->check(!$this->active($d)->exists() && !$this->busy($d),'Terminal busy. Finish the current scan or enrollment first.');
                $prior=$this->jobs()->where('badge',$code)->lockForUpdate()->latest('id')->first();
                if ($resume) {
                    $this->check($prior && (int)$prior->id===$resume && $prior->state==='setup'
                        && $prior->serial===$d->serial_number && (int)$prior->device_id===(int)$d->id
                        && $prior->employee_name===$name && (int)$prior->finger===$finger,'Registration changed.');
                    return $resume;
                }
                $this->check(!$prior && !$this->employee($code)->exists()
                    && !$this->db()->table(DeviceEmployeeRegistrationService::TABLE)->where('employee_code',$code)->exists()
                    && !DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber',$code)->exists()
                    && $this->vacant($code),'Employee ID or PIN already in use. No records changed.');
                return (int)$this->jobs()->insertGetId(['badge'=>$code,'employee_name'=>$name,'device_id'=>$d->id,
                    'serial'=>$d->serial_number,'finger'=>$finger,'state'=>'setup','created_by'=>$actor,'created_epoch'=>time()]);
            });
            // A durable reservation survives an independent directory commit. Only
            // an explicit resume may reconcile that badge with an exact directory match.
            $this->db()->transaction(function () use ($d,$code,$name,$finger,$actor,$resume,$id) {
                $job=$this->jobs()->where('id',$id)->where('state','setup')->lockForUpdate()->firstOrFail();
                Device::query()->whereKey($d->id)->lockForUpdate()->firstOrFail();
                $this->check(!$this->active($d)->exists() && !$this->employee($code)->exists() && $this->vacant($code),
                    'Terminal or badge occupied. Check both directories before continuing.');
                app(DeviceEmployeeRegistrationService::class)->createReviewed($d,$code,$name,$actor,!$resume);
                Employee::query()->create(['employee_id'=>$code,'device_id'=>$d->id,'uid'=>$code,'sync_uid'=>$code,
                    'name'=>$name,'sync_name'=>$name,'status'=>Employee::STATUS_ACTIVE]);
                $this->check($this->matches($job),'Directory verification failed. Review both records.');
                $this->save($id,['state'=>'queue_user','created_epoch'=>time()]);
            });
            return $id;
        });
    }

    private function save(int $id,array $values): void
    {
        $this->jobs()->where('id',$id)->update($values+['updated_at'=>now('UTC')]);
    }

    public function poll(Device $d): ?string
    {
        if (!$this->ready() || !$this->review->ready()) return null;
        Cache::store('file')->put($this->key($d),true,180);
        if (!$this->active($d)->exists()) return null;
        return $this->db()->transaction(function () use ($d) {
            $job=$this->active($d)->lockForUpdate()->first();
            if (!$job) return null;
            if (!in_array($job->state,['queue_user','queue_finger'],true)) return 'OK';
            if ($this->sources($this->review->targets())->get($d->id)?->serial_number!==$job->serial || !$this->matches($job)
                || !$this->vacant($job->badge,(int)$job->finger) || $this->busy($d)) {
                $this->save($job->id,['state'=>'held']);
                return 'OK';
            }
            $payload=EnrollmentProtocol::payload($job);
            $this->save($job->id,['state'=>$job->state==='queue_user'?'user_sent':'finger_sent',
                'sent_epoch'=>time(),'ack_code'=>null]);
            return $payload;
        });
    }

    public function acknowledge(Device $d,array $row): void
    {
        $wire=(int)($row['ID'] ?? $row['CmdID'] ?? $row['id'] ?? 0);
        $code=trim((string)($row['Return'] ?? $row['return'] ?? ''));
        if (!preg_match('/^-?[0-9]{1,9}$/D',$code) || !$this->ready()) return;
        $this->db()->transaction(function () use ($d,$wire,$code) {
            $job=$this->active($d)->where('id',intdiv($wire-1600000000,2))->lockForUpdate()->first();
            if (!$job) return;
            $next=EnrollmentProtocol::ack($job->state,(bool)($wire%2),(int)$code);
            if ($next) $this->save($job->id,['state'=>$next,'ack_code'=>(int)$code]);
        });
    }

    public function observe(Device $d,$rows): void
    {
        if (!$this->ready()) return;
        $this->db()->transaction(function () use ($d,$rows) {
            $job=$this->active($d)->lockForUpdate()->first();
            if (!$job || !($state=EnrollmentProtocol::uploaded($job->state))) return;
            foreach ($rows as $row) {
                if ($row['biometric_type']!=='fingerprint' || (string)$row['employee_code']!==$job->badge
                    || (string)$row['template_index']!==(string)$job->finger) continue;
                $value=(string)$row['template_data'];
                $source=EmployeeBiometric::query()->where('device_id',$d->id)->where('sync_key',$row['sync_key'])->first();
                if (!$source || !$source->employee_id || $source->is_valid===false || !$value
                    || strlen($value)>65536 || base64_decode($value,true)===false
                    || !hash_equals((string)$source->template_data,$value) || !$this->matches($job)) {
                    $this->save($job->id,['state'=>'held']);
                    return;
                }
                $this->save($job->id,['state'=>$state,'source_id'=>$source->id,'version_hash'=>strtoupper(hash('sha256',$value))]);
                return;
            }
        });
    }

    public function destinations(object $job,$devices): array
    {
        if (!$this->review->ready() || $job->state!=='received' || !$job->source_id || !config('zkteco.fingerprint_review_dispatch')
            || !$this->matches($job)) return [];
        $source=EmployeeBiometric::query()->find($job->source_id);
        if (!$source || $source->is_valid===false || (int)$source->device_id!==(int)$job->device_id || (string)$source->employee_code!==$job->badge
            || (string)$source->template_index!==(string)$job->finger || $source->biometric_type!=='fingerprint'
            || !hash_equals($job->version_hash,strtoupper(hash('sha256',(string)$source->template_data)))
            || $devices->firstWhere('id',$job->device_id)?->serial_number!==$job->serial) return [];
        $saved=FingerprintReport::load();
        $key=$job->badge.':'.$job->finger;
        if (FingerprintApproval::disputed($saved,$key)) return [];
        $prior=$this->db()->table(FingerprintReviewService::TABLE)->where('employee_code',$job->badge)
            ->where('finger_slot',$job->finger)->pluck('target_device_id')->all();
        $existing=EmployeeBiometric::query()->where('employee_code',$job->badge)->where('biometric_type','fingerprint')
            ->where('template_index',(string)$job->finger)->pluck('device_id')->all();
        $targets=[];
        foreach ($devices as $device) {
            if ((int)$device->id===(int)$job->device_id || !$this->online($device)
                || isset($saved['slots'][$key][$device->id]) || in_array($device->id,$prior) || in_array($device->id,$existing)) continue;
            $scan=app(FingerprintScan::class)->state($device);
            if (isset($scan['reported'][$key]) || isset($scan['seen'][$key]) || $this->busy($device)) continue;
            if (!TerminalRegistry::allows($device->serial_number,'sync_out')) continue;
            $targets[$device->id]=$device->serial_number;
        }
        ksort($targets);
        return $targets;
    }

    public function stamp(int $actor,object $job,array $targets): string
    {
        return FingerprintApproval::stamp($actor,'enroll-sync',[$job->id,$job->badge,$job->employee_name,
            $job->finger,$job->source_id,$job->version_hash,$targets]);
    }

    public function approve(int $id,int $actor,string $stamp): int
    {
        return $this->db()->transaction(function () use ($id,$actor,$stamp) {
            $job=$this->jobs()->where('id',$id)->lockForUpdate()->firstOrFail();
            Device::query()->whereIn('serial_number',config('zkteco.enrollment_serials',[]))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $targets=$this->destinations($job,$this->review->targets());
            $this->check($targets && hash_equals($this->stamp($actor,$job,$targets),$stamp),
                'The fingerprint or eligible branches changed. Review the refreshed list.');
            $count=$this->review->decide((int)$job->source_id,$job->version_hash,'approve',array_keys($targets),
                true,$actor,$job->badge,null,true);
            $this->check($count>0,'No new deliveries. Review delivery status.');
            return $count;
        });
    }
}
