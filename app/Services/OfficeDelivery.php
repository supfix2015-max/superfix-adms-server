<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Source approval never grants target privileges. The lab badge has no HR identity. */
final class OfficeDelivery
{
    public const HILI='CEG9223661162';
    public const PIN='909092';
    public const SLOT='2';
    public const MARK='office_hili_test';

    public static function target(Device $d): bool
    {
        return $d->serial_number===self::HILI && $d->status===Device::STATUS_ACTIVE
            && in_array(strtolower(trim((string)$d->name)),['hili','al hili','al hili branch'],true);
    }

    public static function lab(object $row): bool
    {
        return (string)$row->employee_code===self::PIN && (string)$row->template_index===self::SLOT
            && $row->biometric_type==='fingerprint' && !$row->employee_id;
    }

    public static function rosterClear(?array $state,array $users,int $id,int $now): bool
    {
        if (!$state || ($state['status']??null)!=='closed' || ($state['return_code']??null)!=='0'
            || (int)($state['device_id']??0)!==$id || !$users || count($users)>=10000
            || ($state['last_batch_at']??0)<=$now-900 || $state['last_batch_at']>$now) return false;
        foreach ($users as $user) {
            if (!isset($user['pin']) || ltrim(trim((string)$user['pin']),'0')===self::PIN) return false;
        }
        return true;
    }

    private static function key(Device $d): string { return 'hili-secure-poll-v1:'.$d->id; }

    public static function notePoll(Device $d,?string $mode,bool $secure): void
    {
        if (!self::target($d)) return;
        if ($secure && FingerprintScan::trusted($mode)) Cache::store('file')->put(self::key($d),true,180);
        else Cache::store('file')->forget(self::key($d));
    }

    public static function ready(Device $d): bool
    {
        return self::target($d) && config('zkteco.fingerprint_review_dispatch',false)
            && TerminalRegistry::allows(self::HILI,'sync_out') && Cache::store('file')->has(self::key($d));
    }

    public static function blocker(Device $d,bool $inFlight=false): ?string
    {
        if (!self::target($d)) return 'Check the Hili terminal identity and online status.';
        if (!$inFlight && app(FingerprintReviewService::class)->ready()) {
            $job=TerminalRegistry::db()->table(FingerprintReviewService::TABLE)
                ->where('target_device_id',$d->id)->where('employee_code',self::PIN)->latest('id')->first(['state']);
            if ($job) return 'Delivery: '.$job->state.'. Check Delivery status and compare a fresh branch scan.';
        }
        if (!self::ready($d)) return 'Waiting for a protected, verified Hili poll with delivery permission.';
        $roster=app(DeviceRosterPreviewService::class);
        if (!self::rosterClear($roster->state(self::HILI),$roster->results(self::HILI),(int)$d->id,time()))
            return 'Confirm a fresh, completed Hili roster without the test ID.';
        if (FingerprintApproval::excluded(self::PIN)
            || DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber',self::PIN)->exists()
            || Employee::withTrashed()->where('employee_id',self::PIN)->orWhere('uid',self::PIN)->orWhere('sync_uid',self::PIN)->exists()
            || TerminalRegistry::db()->table(EmployeeEnrollment::TABLE)->where('badge',self::PIN)->exists())
            return 'Test ID conflicts with a directory record or reserved ID.';
        if (EmployeeBiometric::query()->where('employee_code',self::PIN)->where('device_id',$d->id)->exists())
            return 'A credential is already on file for this ID.';
        $scan=app(FingerprintScan::class)->state($d);
        if ($scan && (FingerprintScan::windowOpen($scan) || !empty($scan['invalid']))) return 'Resolve the Hili scan first.';
        $report=FingerprintReport::load();
        if (FingerprintApproval::disputed($report,self::PIN.':'.self::SLOT)) return 'Conflicting versions on file.';
        if (!$report || !isset($report['branches'][$d->id])) return 'Hili inventory missing.';
        foreach (range(0,9) as $slot) {
            $key=self::PIN.':'.$slot;
            if (isset($scan['seen'][$key]) || isset($scan['reported'][$key]) || isset($report['slots'][$key][$d->id]))
                return 'Hili inventory already contains the test ID.';
        }
        return null;
    }
}
