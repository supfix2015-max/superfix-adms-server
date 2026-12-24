<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

/** Compare stored data only. Never dispatch commands or return a template/digest. */
final class HiliFingerprintCheck
{
    private const BADGE='909092';
    private const SLOT='2';

    public static function compare(array $source,array $destination): string
    {
        if (count($source)!==1 || !preg_match('/^[A-F0-9]{64}$/D',$source[0]??'')) return 'Check office record';
        if (!$destination) return 'No copy in these records';
        if (count($destination)!==1) return 'Multiple records — review required';
        return hash_equals($source[0],(string)$destination[0]) ? 'Exact template match' : 'Different template — do not overwrite';
    }

    private function versions(int $id): array
    {
        return TerminalRegistry::db()->table('adms.employee_biometrics')
            ->where('device_id',$id)->where('employee_code',self::BADGE)
            ->where('biometric_type','fingerprint')->where('template_index',self::SLOT)
            ->selectRaw(FingerprintReviewService::HASH_SQL.' AS digest')->limit(2)->get()->pluck('digest')->all();
    }

    public function report($branches): ?array
    {
        try {
            $ids=Device::query()->where('serial_number',EmployeeEnrollment::OFFICE_SERIAL)->limit(2)->pluck('id');
            $hili=$branches->filter(fn($d)=>in_array(strtolower(trim($d->name)),['hili','al hili','al hili branch'],true));
            if ($hili->count()!==1 || $ids->count()!==1) return null;
            $device=Device::query()->whereKey($hili->first()->id)->where('serial_number',$hili->first()->serial_number)->firstOrFail();
            if ((int)$device->id===(int)$ids->first()) return null;
            $serial=$device->serial_number;
            $source=$this->versions((int)$ids->first());
            $scan=app(FingerprintScan::class)->state($device);
            $key=self::BADGE.':'.self::SLOT;
            $digests=array_values(array_unique(array_filter([$scan['reported'][$key]??null,$scan['seen'][$key]??null])));
            $lookup=app(DeviceRosterPreviewService::class);
            $users=array_filter($lookup->results($serial),fn($r)=>(string)$r['pin']===self::BADGE);
            $summary=PushDiagnostics::display($device->raw_config??[]);
            $directory=DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber',self::BADGE)->exists();
            return [
                'blocker'=>OfficeDelivery::blocker($device),
                'name'=>$device->name,'serial'=>$serial,'poll'=>$summary['poll_at']??'Unknown',
                'transport'=>$summary['transport'],'token'=>$summary['token'],
                'directory'=>$directory?'PIN in HR — stop':'No HR entry',
                'roster'=>!$users?'Account not confirmed':(count($users)===1 && strtoupper(trim(reset($users)['name']))==='TEST'?'TEST listed · verify privileges':'Unexpected account — stop'),
                'stored'=>self::compare($source,$this->versions((int)$device->id)),
                'scan'=>!$scan?'No recent scan':(!empty($scan['invalid'])?'Invalid scan':self::compare($source,$digests)),
                'scan_time'=>empty($scan['last'])?null:gmdate('Y-m-d H:i:s',(int)$scan['last']),
                'scan_label'=>FingerprintScan::label($scan),
                'enrollment'=>app(EmployeeEnrollment::class)->connection($device)==='https'?'Verified':'Not verified',
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
