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

    public function start(Device $device, int $actor): bool
    {
        return $this->change($device, function (&$s) use ($actor) {
            if ($s && (time()-$s['created'] < 300 || (!$s['sent'] && time()-$s['created'] < 3600))) return false;
            $s = ['wire'=>random_int(1500000000,1599999999),'created'=>time(),'actor'=>$actor,
                'sent'=>0,'last'=>0,'ack'=>null,'seen'=>[],'confirmed'=>null,'invalid'=>false];
            return true;
        });
    }

    public static function trusted(?string $mode): bool
    {
        return in_array($mode,['token','verified_ip'],true);
    }

    public function poll(Device $device, string $mode): ?string
    {
        if (!self::trusted($mode) || !$this->state($device)) return null;
        return $this->change($device, function (&$s) use ($device) {
            if (!$s || time()-$s['created'] > 86400) return null;
            if ($s['sent']) {
                if ($s['confirmed'] === null && time()-max($s['last'],$s['sent']) < 120) return 'OK';
                return null;
            }
            $review = app(FingerprintReviewService::class);
            if (!$review->targets()->contains('id',$device->id)) return null;
            if (DB::connection('sqlsrv')->table(FingerprintReviewService::TABLE)
                ->where('target_device_id',$device->id)->whereIn('state',['sent_fp','sent_user'])->exists()) return null;
            $s['sent'] = time();
            return 'C:'.$s['wire'].':DATA QUERY FINGERTMP';
        });
    }

    public function acknowledge(Device $device, array $record): bool
    {
        $wire = trim((string)($record['ID'] ?? $record['CmdID'] ?? $record['id'] ?? ''));
        if (!preg_match('/^15\d{8}$/D',$wire)) return false;
        return $this->change($device, function (&$s) use ($record,$wire) {
            if (!$s || !$s['sent'] || (string)$s['wire'] !== $wire) return false;
            $s['ack'] ??= trim((string)($record['Return'] ?? $record['return'] ?? 'unknown'));
            return true;
        });
    }

    public function observe(Device $device, array $records, bool $trusted): void
    {
        if (!$this->state($device)) return;
        $this->change($device, function (&$s) use ($records,$trusted) {
            if (!$s || !$s['sent']) return;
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
        return $s && $s['sent'] && !$s['invalid'] && $s['ack'] === '0'
            && time()-$s['sent'] < 86400 && time()-max($s['sent'],$s['last']) >= 30
            && count($s['seen']) === $expected;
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
