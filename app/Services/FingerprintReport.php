<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

// Read-only comparison. No raw templates, version digests or command methods.
final class FingerprintReport
{
    public const TABLE='adms.fingerprint_inventory_reports';

    public static function build(array $devices, array $summary, string $digest): array
    {
        $versions=$slots=$branches=$badges=[];
        $last=0;
        foreach ($devices as $device) {
            $id=(int)$device['device'];
            if ($id<=0 || isset($branches[$id]) || $device['ack']!=='0' || !$device['slots']) {
                throw new RuntimeException('Invalid terminal');
            }
            $last=max($last,(int)$device['last']);
            $branches[$id]=['name'=>$device['name'],'received'=>count($device['slots'])];
            foreach ($device['slots'] as $key=>$template) {
                if (!preg_match('/^[0-9]{1,32}:[0-9]$/D',$key) || !is_string($template) || $template==='') {
                    throw new RuntimeException('Invalid slot');
                }
                $badges[explode(':',$key,2)[0]]=true;
                $hash=hash('sha256',$template);
                $versions[$key][$hash] ??= count($versions[$key] ?? [])+1;
                $slots[$key][$id]=$versions[$key][$hash];
            }
        }
        $gaps=$conflicts=$held=0;
        foreach ($slots as $key=>$copies) {
            $gap=count($branches)-count($copies);
            $gaps+=$gap;
            if (count($versions[$key])>1) {
                $conflicts++;
                $held+=$gap;
            }
        }
        $counts=['terminals'=>count($branches),'copies'=>array_sum(array_column($branches,'received')),
            'badges'=>count($badges),'slots'=>count($slots),'conflicts'=>$conflicts,'potential_gaps'=>$gaps,
            'conflict_gaps'=>$held,'other_gaps'=>$gaps-$held];
        if (!$branches || $summary!==$counts) throw new RuntimeException('Summary mismatch');
        ksort($slots,SORT_NATURAL);
        return compact('branches','slots','counts','last','digest');
    }

    public static function load(): ?array
    {
        $db=DB::connection('sqlsrv');
        if (!$db->selectOne("SELECT OBJECT_ID(N'adms.fingerprint_inventory_reports', N'U') AS oid")?->oid) return null;
        $row=$db->table(self::TABLE)->orderByDesc('captured_at')->orderByDesc('id')->first();
        if (!$row) return null;
        $report=json_decode(app('encrypter')->decryptString($row->encrypted_index),true,32,JSON_THROW_ON_ERROR);
        if (!hash_equals($report['digest'],trim($row->archive_digest))) throw new RuntimeException('Archive mismatch');
        return $report;
    }
}
