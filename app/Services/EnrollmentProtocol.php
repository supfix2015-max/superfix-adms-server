<?php

namespace App\Services;

use App\Services\AttendancePush\FingerprintCommands;

final class EnrollmentProtocol
{
    public const ACTIVE=['queue_user','user_sent','queue_finger','finger_sent','await_upload','await_ack'];
    public const TTL=900;

    public static function wire(int $id,bool $finger): int
    {
        if ($id<1 || $id>=50000000) throw new \InvalidArgumentException();
        return 1600000000+2*$id+(int)$finger;
    }

    public static function payload(object $job): string
    {
        if (!preg_match('/^[1-9][0-9]{0,23}$/D',$job->badge)
            || !preg_match('/^[A-Za-z0-9 ._-]{1,40}$/D',$job->employee_name)
            || !preg_match('/^[0-9]$/D',(string)$job->finger)) throw new \InvalidArgumentException();
        $wire=self::wire($job->id,$job->state==='queue_finger');
        return match ($job->state) {
            'queue_user'=>"C:$wire:DATA UPDATE USERINFO PIN={$job->badge}\tName={$job->employee_name}\tPri=0",
            'queue_finger'=>FingerprintCommands::enroll($wire, (string)$job->badge, (int)$job->finger),
        };
    }

    public static function ack(string $state,bool $finger,int $code): ?string
    {
        if (!$finger && $state==='user_sent') return $code===0?'queue_finger':'failed';
        if (!$finger || !in_array($state,['finger_sent','await_ack'],true)) return null;
        if ($code!==0) return 'failed';
        return $state==='await_ack'?'received':'await_upload';
    }

    public static function uploaded(string $state): ?string
    {
        return match ($state) {
            'finger_sent'=>'await_ack','await_upload'=>'received',default=>null,
        };
    }

    public static function protectedTransport(bool $tls,string $remote,string $proto,array $proxies): bool
    {
        return $tls || ($remote!=='' && in_array($remote,$proxies,true) && strtolower($proto)==='https');
    }
}
