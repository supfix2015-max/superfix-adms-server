<?php
// CLI only. Run from Laravel root. STDOUT for export contains ciphertext only.
// Archive v1: one Laravel encryptString(JSON) line per device and a signed
// encrypted footer binding the order and contents of every preceding line.
if (PHP_SAPI !== 'cli') exit(1);

function ensurePreview(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

function readPreview(object $device, $scan, $cache): array {
    $s=$scan->state($device);
    ensurePreview($s && $scan::preliminary($s) && !$scan::windowOpen($s), 'scan unavailable or still collecting');
    ensurePreview(!$s['invalid'] && $s['ack']==='0' && !empty($s['reported']), 'invalid or incomplete response');
    $base='fp-scan:'.$device->id.':'.hash('sha256',(string)$device->serial_number).':stage:'.$s['wire'].':';
    $slots=[];
    foreach ($s['batches'] ?? [] as $index) {
        $cipher=$cache->get($base.$index);
        ensurePreview(is_string($cipher),'expired batch');
        $batch=decrypt($cipher);
        ensurePreview(is_array($batch),'bad batch');
        foreach ($batch as $key=>$value) {
            ensurePreview(is_string($value) && preg_match('/^[0-9]{1,32}:[0-9]$/D',$key)===1
                && ($s['reported'][$key] ?? '')===strtoupper(hash('sha256',$value)), 'template mismatch');
            $slots[$key]=$value;
        }
    }
    ensurePreview(count($slots)===count($s['reported']) && $scan->state($device)===$s,'missing slots or changed scan');
    return ['device'=>(int)$device->id,'serial'=>(string)$device->serial_number,'name'=>(string)$device->name,
        'wire'=>$s['wire'],'sent'=>$s['sent'],'last'=>$s['last'],'ack'=>$s['ack'],'slots'=>$slots];
}

function previewSummary(array $devices): array {
    $versions=$codes=$copies=$serials=[];
    foreach ($devices as $row) {
        ensurePreview(!isset($serials[$row['serial']]) && !empty($row['slots']),'duplicate or empty device');
        $serials[$row['serial']]=true;
        foreach ($row['slots'] as $key=>$value) {
            $codes[explode(':',$key,2)[0]]=true;
            $versions[$key][hash('sha256',$value)]=true;
            $copies[$key]=($copies[$key] ?? 0)+1;
        }
    }
    $conflicts=array_filter($versions,fn($v)=>count($v)>1);
    $held=0;
    foreach ($conflicts as $key=>$_) $held+=count($devices)-$copies[$key];
    $gaps=count($versions)*count($devices)-array_sum($copies);
    return ['terminals'=>count($devices),'copies'=>array_sum($copies),'badges'=>count($codes),
        'slots'=>count($versions),'conflicts'=>count($conflicts),'potential_gaps'=>$gaps,
        'conflict_gaps'=>$held,'other_gaps'=>$gaps-$held];
}

function archivePreview(array $devices, $crypt, $out): void {
    $hash=hash_init('sha256');
    foreach ($devices as $row) {
        $line=$crypt->encryptString(json_encode($row,JSON_THROW_ON_ERROR))."\n";
        hash_update($hash,$line);
        ensurePreview(fwrite($out,$line)===strlen($line),'short write');
    }
    $footer=['type'=>'adms-preliminary-v1','approved'=>false,'created'=>time(),
        'digest'=>hash_final($hash),'summary'=>previewSummary($devices)];
    $line=$crypt->encryptString(json_encode($footer,JSON_THROW_ON_ERROR))."\n";
    ensurePreview(fwrite($out,$line)===strlen($line),'short footer');
}

function verifyPreview($in,$crypt,?callable $consume=null): array {
    $devices=[];
    $hash=hash_init('sha256');
    while (($line=fgets($in))!==false) {
        $row=json_decode($crypt->decryptString(rtrim($line,"\r\n")),true,32,JSON_THROW_ON_ERROR);
        if (($row['type'] ?? '')==='adms-preliminary-v1') {
            ensurePreview($row['approved']===false && $devices && fgets($in)===false &&
                hash_equals($row['digest'],hash_final($hash)) && previewSummary($devices)===$row['summary'],'invalid archive');
            if ($consume) $consume($devices,$row);
            return $row['summary'];
        }
        $devices[]=$row;
        hash_update($hash,$line);
    }
    throw new RuntimeException('missing footer');
}

try {
    require getcwd().'/vendor/autoload.php';
    $app=require getcwd().'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $crypt=$app->make('encrypter');
    if (($argv[1] ?? '')==='import') {
        $report=null;
        $summary=verifyPreview(STDIN,$crypt,function ($devices,$footer) use (&$report) {
            $report=App\Services\FingerprintReport::build($devices,$footer['summary'],$footer['digest']);
        });
        $db=Illuminate\Support\Facades\DB::connection('sqlsrv');
        $table=App\Services\FingerprintReport::TABLE;
        if (!$db->selectOne("SELECT OBJECT_ID(N'adms.fingerprint_inventory_reports', N'U') AS oid")?->oid) {
            fwrite(STDERR,"SCHEMA_REQUIRED: run database/sql/fingerprint_inventory_reports.sql in the ADMS database.\n");
            exit(2);
        }
        $db->transaction(function () use ($db,$table,$report,$crypt) {
            $query=$db->table($table)->where('archive_digest',$report['digest']);
            if (!(clone $query)->lockForUpdate()->first(['id'])) {
                $db->table($table)->insert([
                    'archive_digest'=>$report['digest'],'captured_at'=>$report['last'],
                    'encrypted_index'=>$crypt->encryptString(json_encode($report,JSON_THROW_ON_ERROR)),
                ]);
            }
            $stored=$crypt->decryptString($query->value('encrypted_index'));
            ensurePreview(json_decode($stored,true,32,JSON_THROW_ON_ERROR)===$report,'readback mismatch');
        });
        echo 'IMPORTED '.json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
    } elseif (($argv[1] ?? '')==='verify') {
        $summary=verifyPreview(STDIN,$crypt);
        echo 'VERIFIED '.json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
    } elseif (($argv[1] ?? '')==='export') {
        ensurePreview(!stream_isatty(STDOUT),'redirect output');
        $scan=app(App\Services\FingerprintScan::class);
        $cache=Illuminate\Support\Facades\Cache::store('file');
        $devices=[];
        foreach (app(App\Services\FingerprintReviewService::class)->targets() as $device) {
            $devices[]=readPreview($device,$scan,$cache);
        }
        ensurePreview(count($devices)===(int)($argv[2] ?? 0) && $devices,'unexpected roster');
        archivePreview($devices,$crypt,STDOUT);
    } else throw new RuntimeException('unknown operation');
} catch (Throwable $e) {
    fwrite(STDERR,'FAILED at line '.$e->getLine().' ('.get_class($e)."). No device commands issued.\n");
    exit(1);
}
