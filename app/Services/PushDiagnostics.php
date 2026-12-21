<?php

namespace App\Services;

// Observations only. Never use device metadata to grant permissions.
final class PushDiagnostics
{
    public const INIT='__adms_init_v1';
    public const POLL='__adms_poll_v1';

    public static function reserved(string $field): bool
    {
        return in_array(strtolower($field),['pushcommkey','~pushcommkey',self::INIT,self::POLL],true);
    }

    public static function sample(string $path,array $query,bool $verified,bool $credential,bool $secure,int $now): array
    {
        if ($path==='/iclock/getrequest') {
            return [self::POLL=>['at'=>$now,'token'=>$verified?'matched':($credential?'unverified':'absent'),
                'https'=>$secure]];
        }
        $q=array_change_key_case($query,CASE_LOWER);
        if ($path!=='/iclock/cdata' || !is_string($q['options'] ?? null)
            || strcasecmp(trim($q['options']),'all')!==0) return [];
        $key=$q['pushcommkey'] ?? null;
        return [self::INIT=>['at'=>$now,'present'=>is_string($key) && trim($key)!=='']];
    }

    public static function display(array $metadata): array
    {
        $init=$metadata[self::INIT] ?? [];
        $poll=$metadata[self::POLL] ?? [];
        $version=array_change_key_case($metadata,CASE_LOWER)['pushver'] ?? null;
        $format=static fn($v)=>is_int($v) && $v>0 ? gmdate('d M H:i',$v).' UTC' : null;
        return [
            'version'=>is_string($version) && preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){1,3}$/D',$version)?$version:'—',
            'key'=>match($init['present'] ?? null){true=>'Key present',false=>'No key sent',default=>'Awaiting setup request'},
            'init_at'=>$format($init['at'] ?? null),
            'token'=>match($poll['token'] ?? null){'matched'=>'Token matched','unverified'=>'Credential unverified',
                'absent'=>'No token sent',default=>'Awaiting poll'},
            'transport'=>match($poll['https'] ?? null){true=>'HTTPS',false=>'HTTPS unconfirmed',default=>'—'},
            'poll_at'=>$format($poll['at'] ?? null),
        ];
    }
}
