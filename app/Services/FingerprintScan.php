<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Temporary collection evidence only. The actual inventory and decisions live in SQL.
final class FingerprintScan
{
    private function key(Device $device): string
    {
        return 'fp-scan:'.$device->id.':'.hash('sha256', (string)$device->serial_number);
    }

    public function state(Device $device): array
    {
        $s = Cache::store('file')->get($this->key($device), []);
        return $s && time()-$s['created'] < 86400 ? $s : [];
    }

    private function change(Device $device, callable $callback): mixed
    {
        $cache = Cache::store('file');
        $key = $this->key($device);
        return $cache->lock($key.':lock', 15)->block(5, function () use ($key,$cache,$callback) {
            $state = $cache->get($key, []);
            $before = $state;
            $result = $callback($state);
            if ($state !== $before) $cache->put($key,$state,86400);
            return $result;
        });
    }

    public function start(Device $device, int $actor, bool $preview=false, bool $protectVerified=false): bool
    {
        return $this->change($device, function (&$s) use ($actor,$preview,$protectVerified) {
            if ($protectVerified && $s && time()-$s['created']<86400
                && (!empty($s['confirmed']) || self::trusted($s['mode'] ?? null) || empty($s['preview']))) return false;
            if ($s && self::windowOpen($s)) return false;
            if ($s && ($s['sent'] || !$preview || !empty($s['preview'])) && (time()-$s['created'] < 300 || (!$s['sent'] && time()-$s['created'] < 3600))) return false;
            $s = ['wire'=>random_int(1500000000,1599999999),'created'=>time(),'actor'=>$actor,
                'preview'=>$preview,'repeats'=>0,'reported'=>[],'sent'=>0,'last'=>0,'ack'=>null,'seen'=>[],'confirmed'=>null,'invalid'=>false];
            return true;
        });
    }

    public static function trusted(?string $mode): bool
    {
        return in_array($mode,['token','verified_ip'],true);
    }

    public static function permitsRead(array $s, ?string $mode): bool
    {
        return self::trusted($mode) || (!empty($s['preview']) && $mode==='serial_only_unverified');
    }

    public function hold(Device $device, string $reason): void
    {
        $s=$this->state($device);
        if (!$s || $s['sent'] || ($s['hold'] ?? '')===$reason) return;
        $this->change($device, function (&$s) use ($reason) {
            if ($s && !$s['sent']) $s['hold']=$reason;
        });
    }

    public static function preliminary(array $s): bool
    {
        return ($s['mode'] ?? '')==='serial_only_unverified';
    }

    public static function windowOpen(array $s): bool
    {
        return self::preliminary($s) && $s['sent'] && time()-$s['sent']<900
            && ($s['ack']===null || time()-max($s['last'],$s['ack_at'] ?? $s['sent'])<120);
    }

    // Untagged PUSH batches can include live enrollments. Keep preliminary
    // templates isolated from the authoritative SQL inventory and approval inbox.
    public function stage(Device $device, int $wire, array $records, ?string $ip=null): void
    {
        $this->change($device, function (&$s) use ($device,$wire,$records,$ip) {
            if (!$s || $s['wire']!==$wire || !self::windowOpen($s)) {
                throw new \RuntimeException('Inventory window changed during upload.');
            }
            $batch=[];
            foreach ($records as $r) {
                $key=trim((string)$r['employee_code']).':'.trim((string)$r['template_index']);
                $value=(string)$r['template_data'];
                if (!preg_match('/^\d{1,32}:\d$/D',$key) || $value==='' || strlen($value)>65536
                    || base64_decode($value,true)===false || $r['is_valid']===false) {
                    $s['invalid']=true;
                    continue;
                }
                $digest=strtoupper(hash('sha256',$value));
                if (isset($s['reported'][$key]) && $s['reported'][$key]!==$digest) $s['invalid']=true;
                if (($s['reported'][$key] ?? null)===$digest) {
                    $s['repeats']=($s['repeats'] ?? 0)+1;
                    continue;
                }
                $s['reported'][$key]=$digest;
                $batch[$key]=['template'=>$value,'size'=>$r['data_size'] ?? null,'raw'=>array_filter((array)($r['raw'] ?? []),fn($v)=>$v!==$r['template_data'])];
            }
            if ($batch) {
                $index=count($s['batches'] ?? []);
                $key=$this->key($device).':stage:'.$wire.':'.$index;
                if (!Cache::store('file')->put($key,encrypt($batch),max(1,$s['created']+86400-time()))) {
                    throw new \RuntimeException('Preliminary inventory storage failed.');
                }
                $s['batches'][]=$index;
                $s['from'][$index]=$ip===null ? null : hash('sha256',$ip);
            }
            $s['last']=time();
        });
    }

    /** Everything a finished preview received, per upload: ['from'=>address or null, 'prints'=>['code:slot'=>[template,size,raw]]]. */
    public function staged(Device $device): array
    {
        $s=$this->state($device);
        $out=[];
        foreach (self::finished($s) ? $s['batches'] ?? [] : [] as $index) {
            $batch=Cache::store('file')->get($this->key($device).':stage:'.$s['wire'].':'.$index);
            if ($batch!==null) $out[]=['from'=>$s['from'][$index] ?? null,'prints'=>array_filter(decrypt($batch),'is_array')];
        }
        return $out;
    }

    public static function finished(array $s): bool
    {
        return self::preliminary($s) && $s['sent'] && $s['ack']==='0' && !self::windowOpen($s);
    }

    public function poll(Device $device, string $mode): ?string
    {
        $current=$this->state($device);
        if (!$current) return null;
        if (!self::permitsRead($current,$mode)) {
            $this->hold($device,'Verified token or IP required');
            return null;
        }
        return $this->change($device, function (&$s) use ($device,$mode) {
            if (!$s || !self::permitsRead($s,$mode) || time()-$s['created'] >= 86400) return null;
            if ($s['sent']) {
                if ($s['confirmed'] === null && time()-max($s['last'],$s['sent']) < 120) return 'OK';
                return null;
            }
            $review = app(FingerprintReviewService::class);
            if (!$review->targets()->contains('id',$device->id)) return null;
            if (DB::connection('sqlsrv')->table(FingerprintReviewService::TABLE)
                ->where('target_device_id',$device->id)->whereIn('state',['sent_fp','sent_user'])->exists()) return null;
            unset($s['hold']);
            $s['mode']=$mode;
            $s['sent'] = time();
            return 'C:'.$s['wire'].':DATA QUERY FINGERTMP';
        });
    }

    public function acknowledge(Device $device, array $record, ?string $mode): bool
    {
        $wire = trim((string)($record['ID'] ?? $record['CmdID'] ?? $record['id'] ?? ''));
        if (!preg_match('/^15\d{8}$/D',$wire)) return false;
        return $this->change($device, function (&$s) use ($record,$wire,$mode) {
            if (!$s || !$s['sent'] || (string)$s['wire'] !== $wire) return false;
            if (!self::trusted($mode) && !(self::preliminary($s) && self::permitsRead($s,$mode))) return false;
            if (self::preliminary($s) && !self::windowOpen($s)) return true;
            $s['ack_at'] ??=time();
            $s['ack'] ??= trim((string)($record['Return'] ?? $record['return'] ?? 'unknown'));
            return true;
        });
    }

    public function observe(Device $device, array $records, bool $trusted): void
    {
        if (!$this->state($device)) return;
        $this->change($device, function (&$s) use ($records,$trusted) {
            if (!$s || !$s['sent'] || self::preliminary($s)) return;
            foreach ($records as $row) {
                if ($row['biometric_type'] !== 'fingerprint') continue;
                $key = trim((string)$row['employee_code']).':'.trim((string)$row['template_index']);
                $hash = strtoupper(hash('sha256',(string)$row['template_data']));
                if (!$trusted || !preg_match('/^\d{1,32}:\d$/D',$key) || !$row['template_data']
                    || ($row['is_valid'] !== null && !$row['is_valid'])
                    || (isset($s['seen'][$key]) && $s['seen'][$key] !== $hash)) {
                    $s['invalid'] = true;
                    $s['confirmed'] = null;
                } else {
                    if (!isset($s['seen'][$key])) $s['confirmed'] = null;
                    $s['seen'][$key] = $hash;
                }
                $s['last'] = time();
            }
        });
    }

    public static function confirmable(array $s, int $expected): bool
    {
        return $s && !self::preliminary($s) && $s['sent'] && !$s['invalid'] && $s['ack'] === '0'
            && time()-$s['sent'] < 86400 && time()-max($s['sent'],$s['last']) >= 30
            && count($s['seen']) === $expected;
    }

    public static function label(array $s): string
    {
        if (!$s) return 'No scan';
        if (!$s['sent']) return $s['hold'] ?? 'Waiting for device poll';
        $prefix=self::preliminary($s) ? 'Preliminary · ' : '';
        if ($s['invalid']) return $prefix.'Check upload';
        if ($s['ack']===null) return $prefix.(time()-$s['sent']>900 ? 'No ACK' : 'Await ACK');
        return $prefix.'ACK '.$s['ack'];
    }

    public function confirm(Device $device, int $wire, int $expected, int $actor): void
    {
        $this->change($device, function (&$s) use ($wire,$expected,$actor) {
            if (!self::confirmable($s,$expected) || $wire !== $s['wire']) {
                throw ValidationException::withMessages(['scan'=>'Check the terminal count, acknowledgment and last upload.']);
            }
            $s['confirmed'] = $actor;
        });
    }
}
