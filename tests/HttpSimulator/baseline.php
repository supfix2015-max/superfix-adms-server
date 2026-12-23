<?php

/**
 * Reproduces how the ledger delivery behaves over plain HTTP with every other
 * condition satisfied. Run: php tests/HttpSimulator/baseline.php
 */

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Services\FingerprintReviewService;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/../../vendor/autoload.php';
foreach (['SimConnection', 'SimTerminal', 'Harness'] as $c) {
    require_once __DIR__."/$c.php";
}

$h = new Harness;
$h->provision();
$db = $h->db();
$now = gmdate('Y-m-d H:i:s');
foreach ([['SIMSRC0000001', 'Sim Source'], ['SIMDST0000001', 'Sim Target']] as $i => [$sn, $name]) {
    $db->insert('INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES(?,?)', [$sn, $name]);
    Device::query()->create(['name' => $name, 'serial_number' => $sn, 'sn' => $sn, 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => 'sim-token-'.$i]);
}
$db->insert("INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES('990001','Synthetic One')");
[$src, $dst] = [Device::query()->where('sn', 'SIMSRC0000001')->first(), Device::query()->where('sn', 'SIMDST0000001')->first()];

$env = ['ZKTECO_FINGERPRINT_REVIEW_DISPATCH' => 'true', 'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY' => 'true',
    'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY_SERIALS' => 'SIMSRC0000001,SIMDST0000001'];
$h->start($env);
$h->reload();
$source = new SimTerminal('SIMSRC0000001', $h->port, '203.0.113.10');
$target = new SimTerminal('SIMDST0000001', $h->port, '203.0.113.20');
$source->prints['990001:6'] = Harness::template(1);
$target->user('990001', 'Synthetic One');

echo "A. Tokenless HTTP terminal, dispatch ON, serial allow-listed, job approved\n";
$h->check($source->handshake()['status'] === 200, 'handshake accepted over HTTP');
$h->check($source->upload('990001', 6)['status'] === 200, 'source template uploaded over HTTP');
$bio = EmployeeBiometric::query()->where('employee_code', '990001')->first();
$hash = strtoupper(hash('sha256', $bio->template_data));
$service = app(FingerprintReviewService::class);
$h->check($service->decide($bio->id, $hash, 'approve', [$dst->id], false, 1) === 1, 'approval stored one delivery');
$job = fn () => $db->selectOne('SELECT * FROM adms.fingerprint_sync_reviews ORDER BY id DESC LIMIT 1');
for ($i = 0; $i < 5; $i++) {
    $target->poll();
}
$h->check($target->wire === [] && $job()->state === 'pending_fp', 'OBSERVED: 5 polls, no command sent, job still pending_fp');
$modes = $db->select("SELECT parsed_data FROM adms.raw_logs WHERE endpoint='/iclock/getrequest' AND device_id=? ORDER BY id DESC LIMIT 1", [$dst->id]);
echo '        last poll log: '.$modes[0]->parsed_data."\n";

echo "B. Same job, same HTTP, but the poll carries the device token\n";
$target->token = 'sim-token-1';
$target->poll();
$h->check(count(preg_grep('/FINGERTMP/', $target->wire)) === 1 && $job()->state === 'done', 'delivered and marked done');
$h->check(($target->prints['990001:6'] ?? '') === $source->prints['990001:6'], 'terminal memory holds the exact template');

echo "C. Terminal that acknowledges but stores nothing\n";
$source->prints['990001:7'] = Harness::template(2);
$source->upload('990001', 7);
$bio = EmployeeBiometric::query()->where('employee_code', '990001')->where('template_index', '7')->first();
$service->decide($bio->id, strtoupper(hash('sha256', $bio->template_data)), 'approve', [$dst->id], false, 1);
$target->push = 'ack_only';
$target->poll();
$h->check($job()->state === 'done' && ! isset($target->prints['990001:7']), 'OBSERVED: state=done although nothing was stored');

echo "D. Lost acknowledgement\n";
$source->prints['990001:8'] = Harness::template(3);
$source->upload('990001', 8);
$bio = EmployeeBiometric::query()->where('employee_code', '990001')->where('template_index', '8')->first();
$hash = strtoupper(hash('sha256', $bio->template_data));
$service->decide($bio->id, $hash, 'approve', [$dst->id], false, 1);
$target->faults = ['lose_ack'];
$target->poll();
$db->update('UPDATE adms.fingerprint_sync_reviews SET sent_at=? WHERE id=?', [gmdate('Y-m-d H:i:s', time() - 400), $job()->id]);
$target->push = 'ok';
$target->poll();
$h->check($job()->state === 'unknown', 'timeout ends in unknown');
$h->check($service->decide($bio->id, $hash, 'approve', [$dst->id], false, 1) === 0, 'OBSERVED: re-approval adds nothing, so there is no recovery path');

echo "E. Hili pilot button, terminal polling over HTTP with a valid token\n";
$db->insert("INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES('CEG9223661162','Hili')");
$hili = Device::query()->create(['name' => 'Hili', 'serial_number' => 'CEG9223661162', 'sn' => 'CEG9223661162', 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => 'sim-token-h']);
$t = new SimTerminal('CEG9223661162', $h->port, '203.0.113.30');
$t->token = 'sim-token-h';
$t->poll();
$h->check(str_starts_with((string) \App\Services\OfficeDelivery::blocker($hili), 'Waiting for a protected'), 'OBSERVED: still blocked, because HTTPS itself is required: '.\App\Services\OfficeDelivery::blocker($hili));

echo "F. BIODATA upload (finger No=6)\n";
$source->http('POST', '/iclock/cdata?SN=SIMSRC0000001&table=OPERLOG&OpStamp=1', "BIODATA Pin=990001\tNo=6\tIndex=0\tValid=1\tDuress=0\tType=1\tMajorVer=10\tMinorVer=0\tFormat=0\tTmp=".Harness::template(9)."\n");
$h->check((bool) EmployeeBiometric::query()->where('employee_code', '990001')->where('template_index', '0')->exists(), 'OBSERVED: finger 6 is stored as finger 0');

echo "G. Attendance\n";
$h->check($target->punch('990001', '2026-12-23 08:00:00')['status'] === 200, 'punch accepted');
echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
exit($h->failures ? 1 : 0);
