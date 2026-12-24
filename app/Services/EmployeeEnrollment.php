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
        if (!self::enabled($device)) return false;
        $reason=null;
        return (self::secure($request) && FingerprintScan::trusted($this->review->authorizationMode($request,$device,$token,$reason,true)))
            || self::plain($request,$device);
    }

    /**
     * Terminals limited to HTTP. The serial number is not proof of identity, so this path may only
     * open the scanner prompt an operator asked for. Templates are never sent through it.
     */
    public static function plain(Request $request,Device $device): bool
    {
        $serial=(string)$device->serial_number;
        $sent=$request->query('SN') ?? $request->query('sn');
        return config('zkteco.enrollment_http',false) && self::enabled($device)
            && TerminalRegistry::allows($serial,'fingerprints')
            && strcasecmp($request->getHost(),(string)config('adms_instance.device_host'))===0
            && is_string($sent) && hash_equals($serial,$sent)
            && FingerprintHttpChannel::sourceIp($request)!==null;
    }

    private function key(Device $d): string { return 'enroll-auth:'.$d->id.':'.hash('sha256',$d->serial_number); }

    public function online(Device $d): bool
    {
        return self::enabled($d) && $d->status===Device::STATUS_ACTIVE && Cache::store('file')->has($this->key($d));
    }

    /** 'https' for a verified encrypted poll, 'http' for a terminal that can only be prompted, null when not online. */
    public function connection(Device $d): ?string
    {
        return $this->online($d) ? Cache::store('file')->get($this->key($d)) : null;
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

    public function occupied(Device $d): bool
    {
        return $this->active($d)->exists();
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

    /** What the directories say about an existing employee, before an operator adds a finger. */
    public function lookup(string $badge): ?array
    {
        $id=$this->inventory->identities([$badge])[$badge] ?? [];
        if (empty($id['directory'])) return null;
        $used=EmployeeBiometric::query()->where('employee_code',$badge)->where('biometric_type','fingerprint')
            ->pluck('template_index')->map(fn($v)=>(int)$v)->all();
        foreach (FingerprintReport::load()['slots'] ?? [] as $key=>$copies) {
            if (str_starts_with($key,$badge.':')) $used[]=(int)substr($key,strlen($badge)+1);
        }
        $used=array_values(array_unique($used));
        sort($used);
        return ['badge'=>$badge,'name'=>$id['directory'][0],'label'=>self::label($id['directory'][0]),
            'issue'=>FingerprintApproval::reason($badge,$id),'used'=>$used,'free'=>array_values(array_diff(range(0,9),$used))];
    }

    /** The name as the job table and the terminal protocol accept it. Never written back to a directory. */
    public static function label(string $name): string
    {
        return trim(substr(trim(preg_replace('/[^A-Za-z0-9 ._-]+/u','_',$name) ?: '_'),0,40));
    }

    /** Existing employee: one unambiguous directory record that still carries the name the operator confirmed. */
    private function known(object $job): bool
    {
        $id=$this->inventory->identities([$job->badge])[$job->badge] ?? [];
        return FingerprintApproval::reason($job->badge,$id)===''
            && DeviceEmployeeRegistrationService::sameName(self::label($id['directory'][0]),$job->employee_name);
    }

    /**
     * Adds one finger to an employee who is already in the directory. Only the prompt is sent: no name,
     * no privilege and no directory record changes, and a finger that is already stored is left alone.
     */
    public function addFinger(Device $d,string $badge,string $name,int $finger,int $actor): int
    {
        $this->check($this->online($d),'Wait for the next poll from the chosen terminal.');
        return Cache::store('file')->lock('office-register:'.$badge,90)->block(5,fn () => $this->db()->transaction(function () use ($d,$badge,$name,$finger,$actor) {
            Device::query()->whereKey($d->id)->lockForUpdate()->firstOrFail();
            $person=$this->lookup($badge);
            $this->check($person!==null,'No directory record for this ID.');
            $this->check($person['issue']==='','Resolve this employee first: '.$person['issue'].'.');
            $this->check(hash_equals($person['label'],$name),'The employee name changed. Look the employee up again.');
            $this->check(in_array($finger,$person['free'],true),"Finger $finger is already stored for this employee. Choose another one.");
            $this->check(!$this->active($d)->exists() && !$this->busy($d),'Terminal busy. Finish the current scan or enrollment first.');
            $this->check(!$this->jobs()->where('badge',$badge)->whereIn('state',EnrollmentProtocol::ACTIVE)
                ->where('created_epoch','>',time()-EnrollmentProtocol::TTL)->exists(),'This employee has an open request on another terminal.');
            return (int)$this->jobs()->insertGetId(['badge'=>$badge,'employee_name'=>$name,'device_id'=>$d->id,
                'serial'=>$d->serial_number,'finger'=>$finger,'state'=>'queue_finger','created_by'=>$actor,'created_epoch'=>time()]);
        }));
    }

    /**
     * Frees the terminal, or a number whose setup stopped early. A finger that still arrives is stored for review
     * as usual, and a directory record that was already created stays and keeps the number in use.
     */
    public function cancel(int $id): void
    {
        $this->jobs()->where('id',$id)->whereIn('state',['setup',...EnrollmentProtocol::ACTIVE])
            ->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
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
        return ($r && $r['status']!=='closed') || FingerprintScan::windowOpen($s) || FingerprintHttpProbe::state($d)!==null
            || ($s && (!$s['sent'] || time()-max($s['sent'],$s['last'])<120))
            || $this->db()->table(FingerprintReviewService::TABLE)->where('target_device_id',$d->id)
                ->whereIn('state',['sent_fp','sent_user'])->exists();
    }

    public function start(Device $d,string $code,string $name,int $finger,int $actor,?int $resume=null): int
    {
        $this->check($this->online($d),'Wait for the next poll from the chosen terminal.');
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
                $this->check((!$prior || $prior->state==='cancelled') && !$this->employee($code)->exists()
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

    public function poll(Device $d,bool $secure=true): ?string
    {
        if (!$this->ready() || !$this->review->ready()) return null;
        Cache::store('file')->put($this->key($d),$secure?'https':'http',180);
        if (!$this->active($d)->exists()) return null;
        return $this->db()->transaction(function () use ($d) {
            $job=$this->active($d)->lockForUpdate()->first();
            if (!$job) return null;
            if (!in_array($job->state,['queue_user','queue_finger'],true)) return 'OK';
            if ($this->sources($this->review->targets())->get($d->id)?->serial_number!==$job->serial
                || !($job->state==='queue_user'?$this->matches($job):$this->known($job))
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
                if (!$source || $source->is_valid===false || !$value
                    || strlen($value)>65536 || base64_decode($value,true)===false
                    || !hash_equals((string)$source->template_data,$value) || !$this->known($job)) {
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
        if (!$this->review->ready() || $job->state!=='received' || !$job->source_id || !$this->known($job)) return [];
        $source=EmployeeBiometric::query()->find($job->source_id);
        if (!$source || $source->is_valid===false || (int)$source->device_id!==(int)$job->device_id || (string)$source->employee_code!==$job->badge
            || (string)$source->template_index!==(string)$job->finger || $source->biometric_type!=='fingerprint'
            || !hash_equals($job->version_hash,strtoupper(hash('sha256',(string)$source->template_data)))
            || $this->sources($devices)->firstWhere('id',$job->device_id)?->serial_number!==$job->serial) return [];
        $saved=FingerprintReport::load();
        $key=$job->badge.':'.$job->finger;
        if (FingerprintApproval::disputed($saved,$key)) return [];
        $prior=$this->db()->table(FingerprintReviewService::TABLE)->where('employee_code',$job->badge)
            ->where('finger_slot',$job->finger)->pluck('target_device_id')->all();
        $existing=EmployeeBiometric::query()->where('employee_code',$job->badge)->where('biometric_type','fingerprint')
            ->where('template_index',(string)$job->finger)->pluck('device_id')->all();
        $targets=[];
        foreach ($devices as $device) {
            if ((int)$device->id===(int)$job->device_id || !$this->reaches($device)
                || isset($saved['slots'][$key][$device->id]) || in_array($device->id,$prior) || in_array($device->id,$existing)) continue;
            $scan=app(FingerprintScan::class)->state($device);
            if (isset($scan['reported'][$key]) || isset($scan['seen'][$key]) || $this->busy($device)) continue;
            if (!TerminalRegistry::allows($device->serial_number,'sync_out')) continue;
            $targets[$device->id]=$device->serial_number;
        }
        ksort($targets);
        return $targets;
    }

    /** Verified encrypted terminals as before; HTTP terminals only when delivery is switched on for them. */
    private function reaches(Device $d): bool
    {
        return match ($this->connection($d)) {
            'https'=>(bool)config('zkteco.fingerprint_review_dispatch'),
            'http'=>FingerprintHttpDelivery::delivers((string)$d->serial_number),
            default=>false,
        };
    }

    public function stamp(int $actor,object $job,array $targets): string
    {
        return FingerprintApproval::stamp($actor,'enroll-sync',[$job->id,$job->badge,$job->employee_name,
            $job->finger,$job->source_id,$job->version_hash,$targets]);
    }

    public function approve(int $id,int $actor,string $stamp,?int $only=null): int
    {
        return $this->db()->transaction(function () use ($id,$actor,$stamp,$only) {
            $job=$this->jobs()->where('id',$id)->lockForUpdate()->firstOrFail();
            Device::query()->whereIn('serial_number',config('zkteco.enrollment_serials',[]))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $targets=$this->destinations($job,$this->review->targets());
            $this->check($targets && hash_equals($this->stamp($actor,$job,$targets),$stamp),
                'The fingerprint or eligible branches changed. Review the refreshed list.');
            if ($only!==null) $targets=array_intersect_key($targets,[$only=>1]);
            $this->check((bool)$targets,'Choose one of the listed branches.');
            $count=$this->review->decide((int)$job->source_id,$job->version_hash,'approve',array_keys($targets),
                true,$actor,$job->badge,null,true);
            $this->check($count>0,'No new deliveries. Review delivery status.');
            return $count;
        });
    }
}
