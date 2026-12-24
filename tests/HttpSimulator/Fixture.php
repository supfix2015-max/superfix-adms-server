<?php

namespace Tests\HttpSimulator;

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Services\EmployeeEnrollment;
use App\Services\FingerprintHttpChannel;
use App\Services\FingerprintHttpDelivery;
use App\Services\FingerprintHttpProbe;
use App\Services\FingerprintReviewService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Four synthetic terminals, thirty synthetic people and a clock that can be moved. */
final class Fixture
{
    public const SRC = 'SIMSRC0000001';
    public const DST = 'SIMDST0000001';
    public const OTHER = 'SIMOTH0000001';
    public const OFFICE = EmployeeEnrollment::OFFICE_SERIAL;
    public Harness $h;
    public \Illuminate\Database\Connection $db;
    /** @var array<string,int> */
    public array $id;
    /** @var array<string,SimTerminal> */
    public array $t = [];
    private int $seed = 100;

    public function __construct()
    {
        $this->h = new Harness;
        $this->h->provision();
        $this->db = $this->h->db();
        foreach ([[self::SRC, 'Sim Source'], [self::DST, 'Sim Target'], [self::OTHER, 'Sim Unlisted'], [self::OFFICE, 'Sim Office']] as [$sn, $name]) {
            if ($sn !== self::OFFICE) {
                $this->db->insert('INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES(?,?)', [$sn, $name]);
            }
            Device::query()->create(['name' => $name, 'serial_number' => $sn, 'sn' => $sn, 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => "sim-$sn"]);
        }
        for ($i = 1; $i <= 900; $i++) {
            $this->db->insert('INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES(?,?)', [(string) (990000 + $i), self::name($i)]);
        }
        $this->id = array_map('intval', Device::query()->pluck('id', 'serial_number')->all());
    }

    public static function name(int|string $pin): string
    {
        $i = (int) $pin % 10000;

        return 'Synthetic '.chr(65 + $i % 26).$i;
    }

    public function env(string $mode): array
    {
        return ['ZKTECO_FINGERPRINT_REVIEW_DISPATCH' => 'true', 'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY' => 'true',
            'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY_SERIALS' => implode(',', [self::SRC, self::DST, self::OTHER]),
            'ZKTECO_FINGERPRINT_HTTP_MODE' => $mode, 'ZKTECO_FINGERPRINT_HTTP_SERIALS' => self::DST.','.self::OFFICE,
            'ZKTECO_FINGERPRINT_HTTP_NOT_BEFORE' => gmdate('Y-m-d H:i:s', time() - 60)];
    }

    public function boot(string $mode, array $extra = []): void
    {
        $this->h->start($extra + $this->env($mode));
        $this->h->reload();
        foreach ([[self::SRC, 10, '2.4.0'], [self::DST, 20, '2.4.1'], [self::OTHER, 30, '2.2.14'], [self::OFFICE, 40, '2.4.0']] as [$sn, $n, $v]) {
            $this->t[$sn] ??= new SimTerminal($sn, 0, "203.0.113.$n", $v);
            $this->t[$sn]->port = $this->h->port;
        }
    }

    public function dst(): SimTerminal
    {
        return $this->t[self::DST];
    }

    public function job(?int $n = null): object
    {
        return $n ? $this->db->selectOne('SELECT * FROM adms.fingerprint_sync_reviews WHERE id=?', [$n])
            : $this->db->selectOne('SELECT TOP 1 * FROM adms.fingerprint_sync_reviews ORDER BY id DESC');
    }

    /** Lets time pass for one terminal: every stored moment moves back by the same amount. */
    public function pass(string $serial, int $seconds): void
    {
        // The per-minute request limit is real; simulated minutes must reset it.
        foreach (['terminal:'.strtolower($serial), 'ingress-ip:127.0.0.1'] as $key) {
            RateLimiter::clear(md5('zkteco-ingress'.$key));
        }
        $id = $this->id[$serial];
        $scan = 'fp-scan:'.$id.':'.hash('sha256', $serial);
        foreach (['fp-http-roster:'.$id => ['started', 'last', 'proved'], 'fp-http-probe:'.$id => ['sent', 'acked', 'created'], $scan => ['created', 'sent', 'last', 'ack_at']] as $key => $fields) {
            $s = Cache::store('file')->get($key);
            if (! $s) {
                continue;
            }
            foreach ($fields as $f) {
                if (! empty($s[$f])) {
                    $s[$f] -= $seconds;
                }
            }
            Cache::store('file')->put($key, $s, 3600);
        }
        foreach (['fp-http-user:'.$id => ['at', 'acked'], 'fp-http-answers:'.$id => ['sent', 'acked']] as $key => $fields) {
            if ($s = Cache::store('file')->get($key)) {
                foreach ($fields as $f) {
                    $s[$f] = empty($s[$f]) ? $s[$f] ?? null : $s[$f] - $seconds;
                }
                Cache::store('file')->put($key, $s, 3600);
            }
        }
        if ($s = Cache::store('file')->get('fp-http-identity:'.$id)) {
            $s['open'] = array_map(fn ($q) => ['sent' => $q['sent'] - $seconds] + $q, $s['open']);
            $s['trusted'] = array_map(fn ($until) => $until - $seconds, $s['trusted']);
            $s['rest'] = array_map(fn ($until) => $until - $seconds, $s['rest']);
            Cache::store('file')->put('fp-http-identity:'.$id, $s, 86400);
        }
        foreach ($this->db->select('SELECT id,updated_at,sent_at FROM adms.fingerprint_sync_reviews WHERE target_device_id=?', [$id]) as $r) {
            $back = fn ($v) => $v === null ? null : gmdate('Y-m-d H:i:s', strtotime($v.' UTC') - $seconds);
            $this->db->update('UPDATE adms.fingerprint_sync_reviews SET updated_at=?,sent_at=? WHERE id=?', [$back($r->updated_at), $back($r->sent_at), $r->id]);
        }
    }

    public function settle(): void
    {
        $this->db->update("UPDATE adms.device_registry_events SET recorded_at=? WHERE event_name NOT LIKE 'fp_http%'", [gmdate('Y-m-d H:i:s', time() - 7200)]);
    }

    /** Capture a synthetic template on the source terminal, upload it and approve it for the target. */
    public function approve(string $pin, int $fid, bool $user = false, string $target = self::DST): int
    {
        $src = $this->t[self::SRC];
        $src->user($pin, self::name($pin));
        $src->prints["$pin:$fid"] = Harness::template(++$this->seed);
        $src->upload($pin, $fid);
        $row = EmployeeBiometric::query()->where('device_id', $this->id[self::SRC])->where('employee_code', $pin)->where('template_index', (string) $fid)->firstOrFail();
        app(FingerprintReviewService::class)->decide((int) $row->id, strtoupper(hash('sha256', $row->template_data)), 'approve', [$this->id[$target]], $user, 1);

        return (int) $this->job()->id;
    }

    /** Heartbeats every $gap seconds until the job rests. */
    public function drive(string $serial, int $n, int $max = 40, int $gap = 30): object
    {
        for ($i = 0; $i < $max; $i++) {
            $this->t[$serial]->poll();
            if (! preg_match('/^(pending|sent)_/', $this->job($n)->state)) {
                break;
            }
            $this->pass($serial, $gap);
        }

        return $this->job($n);
    }

    public function probe(string $serial, ?int $biometric = null, int $max = 40): ?array
    {
        $biometric ??= (int) EmployeeBiometric::query()->where('device_id', $this->id[$serial])->orderBy('id')->firstOrFail()->id;
        $this->pass($serial, 900);
        app(FingerprintHttpProbe::class)->start($biometric, 1);
        $device = Device::query()->find($this->id[$serial]);
        for ($i = 0; $i < $max && FingerprintHttpProbe::state($device); $i++) {
            $this->t[$serial]->poll();
            $this->pass($serial, 30);
        }

        return FingerprintHttpProbe::result($serial);
    }

    public function probeFailure(string $serial): ?string
    {
        $r = $this->db->selectOne("SELECT TOP 1 event_name,detail FROM adms.device_registry_events WHERE serial=? AND event_name LIKE 'fp_http_probe%' ORDER BY id DESC", [$serial]);

        return $r?->event_name === FingerprintHttpProbe::FAIL ? json_decode($r->detail, true)['reason'] : null;
    }

    public function reason(string $serial): ?string
    {
        return FingerprintHttpChannel::lastNote(Device::query()->find($this->id[$serial]))['reason'] ?? null;
    }

    public function http(): FingerprintHttpDelivery
    {
        return app(FingerprintHttpDelivery::class);
    }

    public function note(object $job): string
    {
        return explode(':', (string) $job->last_result)[5] ?? (string) $job->last_result;
    }

    public function verbs(SimTerminal $t): array
    {
        return array_values(array_map(fn ($w) => preg_replace('/^(?:\[\w+\] )?C:\d+:DATA (\w+ \w+).*/s', '$1', $w), $t->wire));
    }

    public function refused(callable $call): bool
    {
        try {
            $call();

            return false;
        } catch (\Illuminate\Validation\ValidationException) {
            return true;
        }
    }
}
