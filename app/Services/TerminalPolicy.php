<?php

namespace App\Services;

final class TerminalPolicy
{
    public const RIGHTS=['attendance','fingerprints','preview','enrollment','sync_out'];

    public static function admitted(?object $row,bool $legacy): bool
    {
        return match ($row?->state) {
            'approved'=>true, null,'inherited'=>$legacy, default=>false,
        };
    }

    public static function allows(?object $row,string $right): bool
    {
        if (!in_array($right,self::RIGHTS,true)) return false;
        if (!$row || $row->state==='inherited') return true;
        if ($row->state!=='approved') return false;
        return (bool)($row->$right ?? false);
    }

    public static function change(?object $row,string $ip,int $now): ?string
    {
        if (!$row?->last_ip) return 'first_contact';
        if ($ip===$row->last_ip) return null;
        return $now-(int)$row->last_contact<=120?'rapid_ip_change':'ip_change';
    }

    public static function valid(string $serial): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D',$serial)===1;
    }
}
