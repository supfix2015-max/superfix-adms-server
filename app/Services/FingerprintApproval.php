<?php
namespace App\Services;

use Illuminate\Validation\ValidationException;

final class FingerprintApproval
{
    public static function excluded(string $code): bool
    {
        return in_array($code,config('fingerprint_approvals.excluded',[]),true);
    }

    public static function disputed(?array $report,string $key): bool
    {
        return count(array_unique($report['slots'][$key] ?? []))>1;
    }

    public static function reason(string $code,array $identity): string
    {
        if (self::excluded($code)) return 'Excluded';
        if ($identity['conflict'] ?? false) return 'Name conflict';
        $states=$identity['states'] ?? [];
        if (isset($states['rejected'])) return 'Rejected registration';
        if (isset($states['duplicate'])) return 'Duplicate ID';
        if (isset($states['pending'])) return 'Pending registration';
        $directory=$identity['directory'] ?? [];
        if (!$directory) return 'No directory record';
        if (count($directory)!==1) return 'Multiple directory records';
        if (trim((string)$directory[0])==='') return 'Empty directory name';
        if ($identity['hold'] ?? false) return 'Verify employee';
        return '';
    }

    public static function registrationIssue(string $code,string $name,array $identity): string
    {
        if (self::excluded($code)) return 'Excluded';
        if (!preg_match('/^[0-9]{1,32}$/D',$code) || !preg_match('/^[A-Za-z0-9 ._-]{1,40}$/D',$name)
            || !preg_match('/[A-Za-z]/',$name)) return 'Verify ID and name';
        $states=$identity['states'] ?? [];
        if (isset($states['duplicate']) || isset($states['rejected'])) return 'Resolve prior registration';
        if (!empty($identity['conflict']) || FingerprintInventory::different(array_merge($identity['names'] ?? [],[$name]))) return 'Name conflict';
        $dir=$identity['directory'] ?? [];
        if ($dir && (count($dir)!==1 || !DeviceEmployeeRegistrationService::sameName($dir[0],$name))) return 'Verify directory record';
        return '';
    }

    public static function requireRegistration(string $code,string $name): void
    {
        $identity=app(FingerprintInventory::class)->identities([$code])[$code] ?? [];
        $issue=self::registrationIssue($code,$name,$identity);
        if ($issue!=='') throw ValidationException::withMessages(['registration'=>$issue]);
    }

    public static function stamp(int $actor,string $scope,array $values): string
    {
        return hash_hmac('sha256',serialize([$actor,$scope,$values]),config('app.key'));
    }
}
