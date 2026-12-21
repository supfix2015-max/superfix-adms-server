<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FingerprintIdentityService
{
    public const TABLE = 'adms.fingerprint_identity_links';

    public function __construct(private DeviceEmployeeRegistrationService $registrations) {}

    public function ready(): bool
    {
        return DB::connection('sqlsrv')->selectOne(
            "SELECT OBJECT_ID(N'adms.fingerprint_identity_links',N'U') AS oid"
        )?->oid !== null;
    }

    private function links()
    {
        return DB::connection('sqlsrv')->table(self::TABLE);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['identity'=>$message]);
    }

    private function directory(string $code): ?string
    {
        $rows = DB::connection('legacy_sqlsrv')->table('dbo.Employee')
            ->where('BadgeNumber',$code)->limit(2)->get(['BadgeNumber','NAME']);
        if ($rows->isEmpty()) return null;
        $name = trim((string)$rows->first()->NAME);
        if ($rows->count() !== 1 || trim((string)$rows->first()->BadgeNumber) !== $code
            || $name === '' || mb_strlen($name)>160 || preg_match('/[\x00-\x1F\x7F]/u',$name)) {
            $this->invalid('Ambiguous badge or invalid name. Check the attendance directory.');
        }
        return $name;
    }

    public function linkFor(object $row, string $hash): ?object
    {
        if (!$this->ready()) return null;
        return $this->links()->where('source_biometric_id',$row->id)->where('version_hash',$hash)->first();
    }

    public function describe($rows): bool
    {
        $ready = $this->ready();
        $links = $ready ? $this->links()->whereIn('source_biometric_id',$rows->pluck('id')->all())->get() : collect();
        $codes = $rows->pluck('employee_code')->merge($links->pluck('directory_code'))->uniqueStrict()->values();
        $names = DB::connection('legacy_sqlsrv')->table('dbo.Employee')->whereIn('BadgeNumber',$codes->all())
            ->get(['BadgeNumber','NAME'])->groupBy(fn($r)=>trim((string)$r->BadgeNumber));
        foreach ($rows as $fp) {
            $link = $links->first(fn($l)=>(int)$l->source_biometric_id === (int)$fp->id
                && hash_equals(trim($l->version_hash),$fp->version_hash));
            $fp->directory_code = (string)($link->directory_code ?? $fp->employee_code);
            $matches = $names->get($fp->directory_code, collect());
            $fp->directory_name = $matches->count() === 1 ? trim((string)$matches->first()->NAME) : '';
            $fp->identity_missing = !$link && $matches->isEmpty();
            $fp->identity_valid = $fp->directory_name !== '' && (!$link ||
                ($fp->directory_name === $link->directory_name && !$names->has($fp->employee_code)));
        }
        return $ready;
    }

    private function verifyObservations(int $device, string $code, string $name): void
    {
        if (!$this->registrations->ready()) $this->invalid('Registration records unavailable.');
        $observations = $this->registrations->rows()->where('device_id',$device)->where('employee_code',$code)->get();
        foreach ($observations as $o) {
            if (in_array($o->state,['duplicate','rejected'],true)
                || !DeviceEmployeeRegistrationService::sameName($o->incoming_name,$name)) {
                $this->invalid('Device registration conflicts with this identity. Check the source device.');
            }
        }
    }

    // This path never changes device PINs, punch history or biometric payloads.
    public function resolve(object $row, string $mode, string $code, string $name, ?int $actor): array
    {
        $source = (string)$row->employee_code;
        if (FingerprintApproval::excluded($source) || FingerprintApproval::excluded($code)) {
            $this->invalid('Excluded badge cannot be created or linked.');
        }
        if ($this->registrations->rows()->whereIn('employee_code',[$source,$code])
            ->whereIn('state',['rejected','duplicate'])->exists()) {
            $this->invalid('Resolve rejected or duplicate registrations before linking.');
        }
        $device = Device::query()->findOrFail($row->device_id);
        if (!$this->ready() || $this->directory($source)!==null || $this->linkFor($row,$row->version_hash)) {
            $this->invalid('Identity already resolved or setup incomplete. Refresh the dashboard.');
        }
        $previous = $this->links()->where('source_code',$source)->lockForUpdate()->get();
        if ($previous->contains(fn($l)=>(int)$l->finger_slot===(int)$row->template_index
            && hash_equals(trim($l->version_hash),$row->version_hash))) {
            $this->invalid('This version was already linked from another source. Review its delivery status.');
        }
        if ($previous->contains(fn($l)=>(string)$l->directory_code !== $code)) {
            $this->invalid('Another finger for this source badge was linked to a different employee.');
        }
        if ($mode === 'create') {
            if ($code !== $source || !preg_match('/^[A-Za-z0-9 ._-]{1,40}$/D',$name)
                || !preg_match('/[A-Za-z]/',$name) || preg_match('/^User\s+\d+$/i',$name)) {
                $this->invalid('Use the original badge and a verified name of up to 40 Latin characters.');
            }
        } elseif ($mode === 'link') {
            if ($code === $source || !preg_match('/^[0-9]{1,32}$/D',$code)) $this->invalid('Enter an existing badge.');
            $current = $this->directory($code);
            if ($current===null || ($actor!==null && $current!==$name)) $this->invalid('Employee not found or changed.');
            $name = $current;
        } else {
            $this->invalid('Unsupported decision.');
        }
        if ($mode==='link' && $this->registrations->blocked($code,(int)$device->id)) {
            $this->invalid('Resolve the registration conflict for the destination badge first.');
        }
        $this->verifyObservations((int)$device->id,$source,$name);
        if ($actor!==null) {
            if ($mode==='create') {
                $this->registrations->createReviewed($device,$source,$name,$actor);
            } else {
                $this->links()->insert([
                    'source_biometric_id'=>$row->id,'source_device_id'=>$device->id,
                    'source_code'=>$source,'finger_slot'=>$row->template_index,'version_hash'=>$row->version_hash,
                    'directory_code'=>$code,'directory_name'=>$name,'reviewed_by'=>$actor,
                ]);
            }
        }
        return ['mode'=>$mode,'code'=>$code,'name'=>$name,'source'=>$source,
            'device'=>(int)$device->id,'branch'=>$device->name,'slot'=>(int)$row->template_index,
            'id'=>(int)$row->id,'version'=>$row->version_hash];
    }

    public static function matchesSource(object $row, object $link): bool
    {
        return (int)$row->id === (int)$link->source_biometric_id
            && hash_equals(trim($link->version_hash),strtoupper(hash('sha256',(string)$row->template_data)))
            && (int)$row->device_id === (int)$link->source_device_id
            && (string)$row->template_index === (string)$link->finger_slot
            && (string)$row->employee_code === (string)$link->source_code;
    }

    // This clone is for delivery only. Never persist it as a device observation.
    public function forDelivery(EmployeeBiometric $row, object $link): EmployeeBiometric
    {
        $source = (string)$row->employee_code;
        $code = (string)$link->directory_code;
        if (!self::matchesSource($row,$link) || $this->directory($source)!==null
            || $this->directory($code)!==$link->directory_name) {
            $this->invalid('Linked identity changed. Review the source and directory.');
        }
        $this->verifyObservations((int)$row->device_id,$source,$link->directory_name);
        $copy = clone $row;
        $copy->employee_code = $code;
        $copy->employee_id = Employee::query()->where('employee_id',$code)->value('id');
        return $copy;
    }
}
