<?php

namespace App\Services;

use App\Models\Device;

// Informational only. INFO is not tied to a scan and may be stale.
final class FingerprintTerminalInfo
{
    public static function parse(array $config): array
    {
        $config=array_change_key_case($config, CASE_LOWER);
        $raw=$config['info'] ?? null;
        $parts=is_string($raw) ? explode(',', $raw, 7) : [];
        $number=static function ($value): ?int {
            if (!is_string($value) && !is_int($value)) return null;
            $value=trim((string)$value);
            return preg_match('/^[0-9]{1,8}$/D',$value) ? (int)$value : null;
        };
        return [
            'users'=>$number($parts[1] ?? null),
            'prints'=>$number($parts[2] ?? null),
            'algorithm'=>$number($parts[5] ?? $config['~zkfpversion'] ?? null),
        ];
    }

    public static function compare(array $branches): array
    {
        $devices=Device::query()->whereIntegerInRaw('id',array_keys($branches))
            ->get(['id','name','raw_config'])->keyBy('id');
        $rows=[];
        $matched=$different=$unknown=0;
        foreach ($branches as $id=>$branch) {
            $device=$devices->get($id);
            $info=self::parse($device && $device->name===$branch['name'] ? (array)$device->raw_config : []);
            $delta=$info['prints']===null || $branch['received']===null ? null : $info['prints']-$branch['received'];
            if ($delta===null) $unknown++;
            elseif ($delta===0) $matched++;
            else $different++;
            $rows[$id]=$info+['delta'=>$delta];
        }
        return compact('rows','matched','different','unknown');
    }
}
