<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

final class FingerprintInventory
{
    public function __construct(private FingerprintReviewService $review, private FingerprintScan $scan) {}

    public static function different(array $names): bool
    {
        $first = null;
        foreach ($names as $name) {
            if (trim((string)$name)==='') continue;
            $first ??= $name;
            if (!DeviceEmployeeRegistrationService::sameName($first,$name)) return true;
        }
        return false;
    }

    public function identities(array $codes): array
    {
        $out = [];
        foreach (array_chunk(array_unique(array_map('strval',$codes)),500) as $chunk) {
            foreach (DB::connection('legacy_sqlsrv')->table('dbo.Employee')->whereIn('BadgeNumber',$chunk)->get(['BadgeNumber','NAME']) as $r) {
                $code = trim((string)$r->BadgeNumber);
                $out[$code]['directory'][] = trim((string)$r->NAME);
                $out[$code]['names'][] = trim((string)$r->NAME);
            }
            foreach (Employee::query()->whereIn('employee_id',$chunk)->get(['employee_id','name']) as $r) {
                if (!preg_match('/^User \d+$/i',trim((string)$r->name))) $out[$r->employee_id]['names'][] = $r->name;
            }
            foreach (DB::connection('sqlsrv')->table(DeviceEmployeeRegistrationService::TABLE)
                ->whereIn('employee_code',$chunk)->get(['employee_code','incoming_name','device_id','state']) as $r) {
                $out[$r->employee_code]['names'][] = $r->incoming_name;
                $out[$r->employee_code]['devices'][$r->device_id][] = $r->incoming_name;
                $out[$r->employee_code]['states'][$r->state]=true;
                if (in_array($r->state,['duplicate','pending','rejected'],true)) $out[$r->employee_code]['blocked']=true;
            }
        }
        foreach ($out as &$identity) {
            $identity['names'] = array_values(array_unique(array_filter($identity['names'] ?? [])));
            $identity['conflict'] = self::different($identity['names']);
            $identity['hold'] = $identity['conflict'] || !empty($identity['blocked'])
                || count($identity['directory'] ?? [])!==1 || empty($identity['directory'][0]);
        }
        return $out;
    }

    public function warnings(iterable $rows): array
    {
        try {
            $codes = [];
            foreach ($rows as $row) $codes[] = $row->employee_code;
            return array_filter($this->identities($codes),fn($x)=>$x['conflict']);
        } catch (\Throwable) {
            logger()->warning('Fingerprint identity comparison unavailable');
            return [];
        }
    }

    public static function status(array $scan, string $key, ?string $stored, ?string $decision): string
    {
        if (FingerprintScan::preliminary($scan)) {
            if (isset($scan['reported'][$key])) {
                return $stored!==null && $stored!==$scan['reported'][$key] ? 'Check version' : 'Reported';
            }
            return $stored!==null ? 'Stored' : ($decision ?? 'Unverified');
        }
        if ($stored !== null) {
            if ($stored==='') return 'Invalid';
            return ($scan['seen'][$key] ?? null)===$stored ? 'Present' : 'Stored';
        }
        if (isset($scan['seen'][$key])) return 'Check';
        if ($decision !== null) return $decision;
        return !empty($scan['confirmed']) && FingerprintScan::confirmable($scan,count($scan['seen'])) ? 'Missing' : 'Unverified';
    }

    public function snapshot(): array
    {
        $devices = $this->review->targets()->keyBy('id');
        $scans = $groups = $history = $rejected = $sources = [];
        foreach ($devices as $id=>$device) $scans[$id]=$this->scan->state($device);
        $db=DB::connection('sqlsrv');
        $records=$db->table('adms.employee_biometrics')->where('biometric_type','fingerprint')
            ->whereIntegerInRaw('device_id',$devices->keys()->all())
            ->select(['id','employee_code','template_index','device_id','is_valid'])
            ->selectRaw(FingerprintReviewService::HASH_SQL.' AS digest, DATALENGTH(template_data) AS bytes')
            ->orderBy('employee_code')->orderBy('template_index')->orderBy('id')->get();
        foreach ($records as $r) {
            $key=$r->employee_code.':'.$r->template_index;
            $hash=trim((string)$r->digest);
            $valid=($r->is_valid===null || $r->is_valid) && $r->bytes>0 && strlen($hash)===64 && preg_match('/^\d{1,32}:\d$/D',$key);
            $groups[$key]['code']=(string)$r->employee_code;
            $groups[$key]['slot']=$r->template_index;
            $groups[$key]['copies'][$r->device_id]=$valid ? $hash : '';
            $groups[$key]['versions'][$valid ? $hash : 'invalid']=true;
            if ($valid && !FingerprintScan::preliminary($scans[$r->device_id]) && ($scans[$r->device_id]['seen'][$key] ?? null)===$hash && !$scans[$r->device_id]['invalid']) {
                $sources[$key] ??= [(int)$r->id,$hash,(int)$r->device_id];
            }
        }
        foreach ($scans as $scan) {
            if (!FingerprintScan::preliminary($scan)) continue;
            foreach ($scan['reported'] as $key=>$hash) {
                [$code,$slot]=explode(':',$key,2);
                $groups[$key]['code']=$code;
                $groups[$key]['slot']=$slot;
                $groups[$key]['versions'][$hash]=true;
                $groups[$key]['preliminary']=true;
            }
        }
        foreach ($db->table(FingerprintReviewService::TABLE)->orderBy('id')
            ->get(['employee_code','finger_slot','target_device_id','state','source_biometric_id','version_hash']) as $r) {
            $key=$r->employee_code.':'.$r->finger_slot;
            if ($r->state==='rejected') $rejected[$key][trim($r->version_hash)]=true;
            else $history[$key][$r->target_device_id]=$r->state;
        }
        $identities=$this->identities(array_column($groups,'code'));
        $saved=FingerprintReport::load();
        $rows=$plan=[];
        $totals=array_count_values(array_column($groups,'code'));
        foreach ($groups as $key=>$group) {
            $code=$group['code'];
            $identity=$identities[$code] ?? ['names'=>[],'conflict'=>false,'hold'=>true];
            $source=$sources[$key] ?? null;
            $mixed=count($group['versions'])>1 || isset($group['versions']['invalid']);
            $reason=match (true) {
                FingerprintApproval::excluded($code)=>'Excluded',
                FingerprintApproval::disputed($saved,$key)=>'Saved template conflict',
                $identity['hold']=>FingerprintApproval::reason($code,$identity),
                $mixed=>'Slot conflict / invalid',
                !$source && !empty($group['preliminary'])=>'Verify source',
                !$source=>'Await source upload',
                isset($rejected[$key][$source[1]])=>'Rejected',
                default=>'',
            };
            $cells=$missing=[];
            foreach ($scans as $id=>$scan) {
                $cells[$id]=self::status($scan,$key,$group['copies'][$id] ?? null,$history[$key][$id] ?? null);
                if ($cells[$id]==='Missing') $missing[]=$id;
            }
            if ($reason==='' && $missing) {
                $plan[$key]=[$source[0],$source[1],$code,$missing,$identity['directory'][0],
                    array_map(fn($id)=>[$scans[$id]['wire'],$devices[$id]->serial_number],$missing)];
            }
            $rows[$key]=compact('code','identity','reason','cells','missing')+['slot'=>$group['slot'],'total'=>$totals[$code]];
        }
        return compact('devices','scans','rows','plan');
    }
}
