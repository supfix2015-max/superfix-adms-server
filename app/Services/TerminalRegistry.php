<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TerminalRegistry
{
    const TABLE='adms.device_registry';
    const EVENTS='adms.device_registry_events';

    public static function db() { return DB::connection('sqlsrv'); }
    public static function rows() { return self::db()->table(self::TABLE); }

    public static function ready(): bool
    {
        // Do not cache absence during rollout. An installed registry must never
        // silently revert to the old admission policy on a database error.
        $cache=Cache::store('file');
        if ($cache->has('terminal-registry-v1')) return true;
        $ok=(bool)self::db()->selectOne("SELECT OBJECT_ID(N'adms.device_registry',N'U') AS oid")?->oid;
        if ($ok) $cache->put('terminal-registry-v1',true,600);
        return $ok;
    }

    public static function row(string $serial): ?object
    {
        return self::ready()?self::rows()->where('serial',$serial)->first():null;
    }

    public static function allows(string $serial,string $right): bool
    {
        return TerminalPolicy::allows(self::row($serial),$right);
    }

    public static function preview(string $serial): bool
    {
        $row=self::row($serial);
        return TerminalPolicy::allows($row,'preview') && ($row?->state==='approved'
            || in_array($serial,config('zkteco.fingerprint_review_serial_only_serials',[]),true));
    }

    public static function audit(string $serial,string $event,string $detail,?int $actor=null): void
    {
        self::db()->table(self::EVENTS)->insert(['serial'=>$serial,'event_name'=>$event,
            'detail'=>mb_substr($detail,0,512),'actor'=>$actor]);
    }

    public static function contact(Request $request,string $serial,bool $legacy): bool
    {
        if (!self::ready()) return $legacy;
        $row=self::rows()->where('serial',$serial)->first();
        if ($row && $serial!==$row->serial) return false;
        $admit=TerminalPolicy::admitted($row,$legacy);
        $request->attributes->set('terminal_policy',$row);
        $request->attributes->set('terminal_local_only',!$legacy);
        if (!TerminalPolicy::valid($serial) || !in_array($request->path(),['iclock/getrequest','iclock/cdata'],true)) return $admit;
        $proxies=config('zkteco.registry_proxies',[]);
        $ip=FingerprintReviewService::verifiedSourceIp((string)$request->server('REMOTE_ADDR'),
            (string)$request->header('X-Forwarded-For',''),$proxies);
        if ($row && (!$ip || $row->last_ip===$ip) && time()-(int)$row->last_contact<45) return $admit;
        if (!$row && !$legacy && !config('zkteco.auto_register_devices',false)) return false;
        if (!$admit && !Cache::store('file')->add('terminal-seen:'.hash('sha256',$serial),true,45)) return false;
        try {
            self::db()->transaction(function () use ($ip,$serial,$legacy,$proxies) {
                $row=self::rows()->where('serial',$serial)->lockForUpdate()->first();
                if (!$row) {
                    if (!$legacy && self::rows()->where('state','pending')->count()>=100) return;
                    self::rows()->insert(['serial'=>$serial,'state'=>$legacy?'inherited':'pending']);
                } elseif ($row->serial!==$serial || in_array($row->state,['paused','rejected'],true)) return;
                $now=time();
                // Missing forwarding metadata must not interrupt device discovery or erase a prior observation.
                $event=$ip ? TerminalPolicy::change($row,$ip,$now,$proxies) : null;
                $patch=['last_contact'=>$now];
                if ($ip) $patch['last_ip']=$ip;
                if ($event) {
                    $patch['previous_ip']=$event==='forwarded_ip_baseline' ? null : $row?->last_ip;
                    if ($event==='rapid_ip_change') $patch['overlap_at']=$now;
                    self::audit($serial,$event,($row?->last_ip ?? '—').' → '.$ip);
                }
                self::rows()->where('serial',$serial)->update($patch);
            },3);
        } catch (\Throwable) {
            // Failure to log telemetry cannot admit a new serial or lose an attendance upload.
            logger()->warning('Device contact history unavailable');
        }
        return $admit;
    }

    public static function defaults(string $serial,?object $row,bool $legacy): array
    {
        if ($row && !in_array($row->state,['inherited','pending','rejected'],true)) {
            return array_values(array_filter(TerminalPolicy::RIGHTS,fn($k)=>(bool)$row->$k));
        }
        if (!$legacy) return ['attendance','fingerprints'];
        $rights=['attendance','fingerprints','enrollment','sync_out'];
        if (in_array($serial,config('zkteco.fingerprint_review_serial_only_serials',[]),true)) $rights[]='preview';
        return $rights;
    }

    private static function require(bool $test,string $message): void
    {
        if (!$test) throw ValidationException::withMessages(['device'=>$message]);
    }

    public static function update(array $data,int $actor): void
    {
        $sn=$data['serial'];
        self::require(self::ready() && TerminalPolicy::valid($sn),'Check the serial number and database setup.');
        self::db()->transaction(function () use ($sn,$data,$actor) {
            $row=self::rows()->where('serial',$sn)->lockForUpdate()->first();
            $action=$data['action'];
            self::require((!$row || $row->serial===$sn) && (int)($row->revision ?? 0)===(int)$data['revision'],
                'Device settings changed. Refresh before saving.');
            $devices=Device::withTrashed()->where(fn($q)=>$q->where('serial_number',$sn)->orWhere('sn',$sn))->lockForUpdate()->get();
            $d=$devices->first();
            if ($action==='register') {
                self::require(!$row && !$d && !in_array($sn,config('adms_pilot.serials',[]),true)
                    && !DB::connection('legacy_sqlsrv')->table('dbo.Device')->where('DeviceSerialNumber',$sn)->exists(),
                    'Serial already known. Check its existing fleet record.');
                self::rows()->insert(['serial'=>$sn,'state'=>'pending','branch'=>$data['branch'],'model'=>$data['model'] ?? null,
                    'changed_by'=>$actor,'changed_at'=>now('UTC'),'revision'=>1]);
                self::audit($sn,'registered_pending',$data['branch'],$actor);
                return;
            }
            self::require($row || $d,'Unknown serial.');
            $patch=['changed_by'=>$actor,'changed_at'=>now('UTC'),'revision'=>(int)$data['revision']+1];
            if ($action==='reject') {
                self::require($row && $row->state==='pending','Only pending devices can be rejected.');
                $patch['state']='rejected';
            } elseif ($action==='pause') {
                self::require($row?->state==='approved','Save the device policy before pausing.');
                $patch['state']='paused';
            } else {
                self::require($devices->count()<=1 && (!$d || (!$d->trashed() && $d->serial_number===$sn && (!$d->sn || $d->sn===$sn))),
                    'Serial collision or archived device. Check the device fleet.');
                self::require(!\Illuminate\Support\Facades\Schema::hasTable('deleted_device_serials')
                    || !DB::table('deleted_device_serials')->where('serial_number',$sn)->exists(),'Deleted serial is blocked.');
                $patch+=['state'=>'approved','branch'=>$data['branch'],'model'=>$data['model'] ?? null];
                foreach (TerminalPolicy::RIGHTS as $key) $patch[$key]=(int)in_array($key,$data['rights'] ?? [],true);
                if (!DB::connection('legacy_sqlsrv')->table('dbo.Device')->where('DeviceSerialNumber',$sn)->exists()) {
                    $patch['preview']=$patch['enrollment']=$patch['sync_out']=0;
                }
                self::require(!$patch['preview'] || $patch['fingerprints'],'Enable fingerprint uploads before requesting previews.');
                self::require(!$patch['enrollment'] || $patch['fingerprints'],'Enrollment requires fingerprint uploads.');
                if ($d) $d->forceFill(['name'=>$data['branch']])->save();
                else Device::query()->create(['name'=>$data['branch'],'sn'=>$sn,'serial_number'=>$sn,
                    'ip_address'=>'0.0.0.0','port'=>(int)config('zkteco.default_device_port',8000),
                    'status'=>Device::STATUS_OFFLINE,'api_token'=>Str::random(40)]);
            }
            if ($row) self::rows()->where('serial',$sn)->update($patch);
            else self::rows()->insert($patch+['serial'=>$sn]);
            $granted=array_filter(TerminalPolicy::RIGHTS,fn($key)=>!empty($patch[$key]));
            self::audit($sn,$patch['state'],($patch['branch'] ?? '').' · '.($patch['model'] ?? '').' · '.implode(', ',$granted),$actor);
        },3);
    }
}
