<?php

/**
 * End-to-end simulation of plain-HTTP fingerprint delivery.
 * Real routes, middleware, services and TCP; synthetic people, random templates.
 * Run: php tests/HttpSimulator/run.php
 */

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Services\EmployeeEnrollment;
use App\Services\FingerprintHttpDelivery;
use App\Services\FingerprintReviewService;
use App\Services\OfficeFingerprintInbox;
use Illuminate\Validation\ValidationException;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/../../vendor/autoload.php';
foreach (['SimConnection', 'SimTerminal', 'Harness'] as $c) {
    require_once __DIR__."/$c.php";
}

const SRC = 'SIMSRC0000001', DST = 'SIMDST0000001', OTHER = 'SIMOTH0000001', OFFICE = EmployeeEnrollment::OFFICE_SERIAL;
$h = new Harness;
$h->provision();
$db = $h->db();
foreach ([[SRC, 'Sim Source'], [DST, 'Sim Target'], [OTHER, 'Sim Unlisted'], [OFFICE, 'Sim Office']] as [$sn, $name]) {
    if ($sn !== OFFICE) {
        $db->insert('INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES(?,?)', [$sn, $name]);
    }
    Device::query()->create(['name' => $name, 'serial_number' => $sn, 'sn' => $sn, 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => "sim-$sn"]);
}
for ($i = 1; $i <= 30; $i++) {
    $db->insert('INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES(?,?)', [(string) (990000 + $i), 'Synthetic '.chr(64 + ($i - 1) % 26 + 1).$i]);
}
$id = Device::query()->pluck('id', 'serial_number')->all();
$base = ['ZKTECO_FINGERPRINT_REVIEW_DISPATCH' => 'true', 'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY' => 'true',
    'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY_SERIALS' => implode(',', [SRC, DST, OTHER])];
$on = $base + ['ZKTECO_FINGERPRINT_HTTP_DELIVERY' => 'true', 'ZKTECO_FINGERPRINT_HTTP_SERIALS' => DST.','.OFFICE,
    'ZKTECO_FINGERPRINT_HTTP_NOT_BEFORE' => gmdate('Y-m-d H:i:s', time() - 60)];

$src = $dst = $other = $office = null;
$boot = function (array $env) use ($h, &$src, &$dst, &$other, &$office) {
    $h->start($env);
    $h->reload();
    $old = [$src, $dst, $other, $office];
    foreach ([[SRC, 10], [DST, 20], [OTHER, 30], [OFFICE, 40]] as $i => [$sn, $n]) {
        $t = new SimTerminal($sn, $h->port, "203.0.113.$n", $i === 2 ? '2.2.14' : '2.4.0');
        if ($old[$i]) {
            [$t->users, $t->prints, $t->wire] = [$old[$i]->users, $old[$i]->prints, $old[$i]->wire];
        }
        match ($i) { 0 => $src = $t, 1 => $dst = $t, 2 => $other = $t, 3 => $office = $t };
    }
};
$job = fn (?int $n = null) => $n ? $db->selectOne('SELECT * FROM adms.fingerprint_sync_reviews WHERE id=?', [$n])
    : $db->selectOne('SELECT * FROM adms.fingerprint_sync_reviews ORDER BY id DESC LIMIT 1');
$age = function (int $n, int $seconds) use ($db) {
    $at = gmdate('Y-m-d H:i:s', time() - $seconds);
    $db->update("UPDATE adms.fingerprint_sync_reviews SET updated_at=?, sent_at=CASE WHEN sent_at IS NULL THEN NULL ELSE ? END WHERE id=?", [$at, $at, $n]);
};
$settle = fn () => $db->update('UPDATE adms.device_registry_events SET recorded_at=?', [gmdate('Y-m-d H:i:s', time() - 7200)]);
$seed = 100;
/** Capture a synthetic template on the source terminal, upload it and approve it for the target. */
$approve = function (string $pin, int $fid, bool $user = false, ?string $target = null) use (&$src, &$seed, $id, $job) {
    $src->users[$pin] = 'x';
    $src->prints["$pin:$fid"] = Harness::template(++$seed);
    $src->upload($pin, $fid);
    $row = EmployeeBiometric::query()->where('device_id', $id[SRC])->where('employee_code', $pin)->where('template_index', (string) $fid)->firstOrFail();
    app(FingerprintReviewService::class)->decide($row->id, strtoupper(hash('sha256', $row->template_data)), 'approve', [$id[$target ?? DST]], $user, 1);

    return (int) $job()->id;
};
/** Poll until the job rests; empty-slot answers need the grace period to pass. */
$drive = function (SimTerminal $t, int $n, int $max = 14) use ($job, $age) {
    for ($i = 0; $i < $max; $i++) {
        $t->poll();
        $j = $job($n);
        if (str_contains((string) $j->last_result, '+:')) {
            $age($n, 60);
        }
        if (! preg_match('/^(pending|sent)_/', $j->state)) {
            break;
        }
    }

    return $job($n);
};
$pushes = fn (SimTerminal $t) => count(preg_grep('/^C:\d+:DATA UPDATE FINGERTMP/', $t->wire));

echo "0. Switch OFF: nothing changes\n";
$boot($base);
foreach ([$src, $dst, $other, $office] as $t) {
    $h->check($t->handshake()['status'] === 200, "1 registration: {$t->serial} ({$t->version}) handshake over HTTP");
    $t->poll();
}
$old = $approve('990001', 1);
$dst->users['990001'] = 'x';
$dst->poll();
$dst->poll();
$h->check($pushes($dst) === 0 && $job($old)->last_result === null, 'approved job is untouched while the switch is off');
$db->update("UPDATE adms.fingerprint_sync_reviews SET created_at='2026-12-01 00:00:00' WHERE id=?", [$old]);

echo "1. Channel checks\n";
$boot($on);
$new = $approve('990002', 2, true);
$dst->poll();
$reason = fn () => \Illuminate\Support\Facades\Cache::store('file')->get(FingerprintHttpDelivery::noteKey(Device::query()->find($id[DST])))['reason'] ?? null;
$h->check($reason() === 'source_ip_not_yet_stable' && $pushes($dst) === 0, '2 polling: a brand-new source address is held, with a recorded reason');
$settle();
$spoof = new SimTerminal(DST, $h->port, '198.51.100.77');
$spoof->poll();
$h->check($spoof->wire === [], 'same serial from another address receives nothing');
$dst->poll();
$h->check($reason() === 'serial_seen_from_two_addresses' && $dst->wire === [], 'overlap freezes the serial instead of guessing');
$db->update('UPDATE adms.device_registry SET overlap_at=NULL');
$settle();
$private = new SimTerminal(DST, $h->port, '10.0.0.5');
$private->poll();
$h->check($private->wire === [], 'a private (proxy) address is not accepted as a terminal');
$db->update("UPDATE adms.device_registry SET overlap_at=NULL, last_ip='203.0.113.20' WHERE serial=?", [DST]);
$settle();

echo "2. Successful delivery, verified by read-back\n";
$j = $drive($dst, $new);
$h->check($j->state === 'done' && $j->last_result === 'http:verified:1:u:n:exact', '3-5 generated, delivered, acknowledged: '.$j->last_result);
$verbs = array_values(array_map(fn ($w) => preg_replace('/^C:\d+:(DATA \w+ \w+).*/s', '$1', $w), preg_grep('/^C:/', $dst->wire)));
$h->check($verbs === ['DATA QUERY FINGERTMP', 'DATA UPDATE USERINFO', 'DATA UPDATE FINGERTMP', 'DATA QUERY FINGERTMP'], '10 verification: order is read, user, template, read');
$h->check($dst->prints['990002:2'] === $src->prints['990002:2'], 'terminal memory equals the source template');
$h->check($job($old)->state === 'pending_fp' && ! isset($dst->prints['990001:1']), 'approval older than NOT_BEFORE was not released');
$before = count($dst->wire);
$dst->poll();
$dst->poll();
$h->check(count($dst->wire) === $before, '8 duplicates: finished job is never sent again');

echo "3. Failures\n";
$dst->push = 'reject';
$dst->users['990003'] = 'x';
$n = $approve('990003', 3);
$j = $drive($dst, $n);
$h->check($j->state === 'failed' && str_ends_with($j->last_result, 'fp_return_-9'), '6 failed ACK: '.$j->last_result);
$dst->push = 'ack_only';
$dst->users['990004'] = 'x';
$n4 = $approve('990004', 4);
$j = $drive($dst, $n4);
$h->check($j->state === 'unknown' && str_ends_with($j->last_result, 'acknowledged_but_not_stored'), '6 ACK 0 without storage is NOT success: '.$j->last_result);
$dst->push = 'corrupt';
$dst->users['990005'] = 'x';
$j = $drive($dst, $approve('990005', 5));
$h->check($j->state === 'unknown' && str_ends_with($j->last_result, 'stored_template_differs'), 'altered template detected: '.$j->last_result);
$dst->push = 'ok';
$j = $drive($dst, $approve('990006', 6));
$h->check($j->state === 'failed' && ! isset($dst->prints['990006:6']), 'template for a user missing on the terminal fails visibly: '.$j->last_result);

echo "4. Timeout and retry\n";
$dst->push = 'silent';
$dst->users['990007'] = 'x';
$n = $approve('990007', 7);
$dst->poll();
$age($n, 60);
$dst->poll();
$sent = $pushes($dst);
$dst->poll();
$dst->poll();
$h->check($job($n)->state === 'sent_fp' && $pushes($dst) === $sent, '8 duplicates: no resend while an ACK is outstanding');
$age($n, 400);
$dst->push = 'ok';
$dst->poll();
$h->check($job($n)->state === 'unknown' && str_ends_with($job($n)->last_result, 'no_ack_fp'), '7 timeout: '.$job($n)->last_result);
$dst->reply(FingerprintReviewService::ledgerId($n, true), 0);
$h->check($job($n)->state === 'unknown', 'late ACK changes nothing');
$http = app(FingerprintHttpDelivery::class);
$http->retry($n, 1);
$j = $drive($dst, $n);
$h->check($j->state === 'done' && str_contains($j->last_result, ':2:'), '9 retry: explicit second attempt verified: '.$j->last_result);
$dst->prints['990004:4'] = $src->prints['990004:4'];
$sent = $pushes($dst);
$http->retry($n4, 1);
$j = $drive($dst, $n4);
$h->check($j->state === 'already_present' && $pushes($dst) === $sent, '9 retry reads first: already stored, not sent twice');
$refused = 0;
foreach ([[$new, 1], [$n4, 1], [$n, 0]] as $args) {
    try {
        $http->retry(...$args);
    } catch (ValidationException) {
        $refused++;
    }
}
$h->check($refused === 3, 'finished jobs and anonymous retries are refused');
$dst->push = 'reject';
$dst->users['990008'] = 'x';
$n = $approve('990008', 8);
$drive($dst, $n);
$http->retry($n, 1);
$drive($dst, $n);
$http->retry($n, 1);
$drive($dst, $n);
try {
    $http->retry($n, 1);
    $h->check(false, 'attempt limit');
} catch (ValidationException) {
    $h->check(true, 'attempt limit stops after 3');
}
$dst->push = 'ok';

echo "5. Never overwrite\n";
$dst->users['990009'] = 'x';
$dst->prints['990009:9'] = Harness::template(9999);
$n = $approve('990009', 9);
$sent = $pushes($dst);
$j = $drive($dst, $n);
$h->check($j->state === 'conflict' && $pushes($dst) === $sent && $dst->prints['990009:9'] === Harness::template(9999), 'occupied slot the server did not know about is left alone');
$dst->users['990010'] = 'x';
$dst->duplicateAcks = true;
$n = $approve('990010', 0);
$sent = $pushes($dst);
$j = $drive($dst, $n);
$h->check($j->state === 'done' && $pushes($dst) === $sent + 1, 'duplicate ACKs: one template command, one result');
$dst->duplicateAcks = false;
$n = $approve('990011', 1);
$dst->users['990011'] = 'x';
$sent = $pushes($dst);
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 4; $i++) {
    $c = curl_init("http://127.0.0.1:{$h->port}/iclock/getrequest?SN=".DST);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: at1.superfix.ae', 'X-Forwarded-For: 203.0.113.20']]);
    curl_multi_add_handle($multi, $handles[] = $c);
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running);
$got = array_filter(array_map('curl_multi_getcontent', $handles), fn ($b) => str_starts_with((string) $b, 'C:'));
$h->check(count($got) === 1, 'four simultaneous polls: exactly one command issued');
$dst->reply(FingerprintHttpDelivery::queryId($n, 'pre'), 0);
$age($n, 60);
$h->check($drive($dst, $n)->state === 'done', 'and the job still completes');

echo "6. Query support\n";
$dst->queryError = -1004;
$dst->users['990012'] = 'x';
$sent = $pushes($dst);
$j = $drive($dst, $approve('990012', 2));
$h->check($j->state === 'failed' && $pushes($dst) === $sent && str_ends_with($j->last_result, 'pre_return_-1004'), 'terminal without template queries gets nothing: '.$j->last_result);
$dst->queryError = null;
$dst->emptyCode = -1;
$n = $approve('990013', 3);
$dst->users['990013'] = 'x';
$j = $drive($dst, $n);
$h->check($j->state === 'failed' && str_ends_with($j->last_result, 'pre_return_-1'), 'unknown "empty" code is held until calibrated');
$boot($on + ['ZKTECO_FINGERPRINT_HTTP_EMPTY_CODES' => '-1']);
$dst->emptyCode = -1;
app(FingerprintHttpDelivery::class)->retry($n, 1);
$h->check($drive($dst, $n)->state === 'done', 'and works once the calibrated code is configured');

echo "7. Compatibility and isolation\n";
$dst->algorithm = '9';
$dst->users['990014'] = 'x';
$sent = $pushes($dst);
$j = $drive($dst, $approve('990014', 4));
$h->check($j->state === 'failed' && str_ends_with($j->last_result, 'algorithm_mismatch') && $pushes($dst) === $sent, 'different fingerprint algorithm is blocked: '.$j->last_result);
$dst->algorithm = '10';
$dst->poll();
$n = $approve('990015', 5);
$db->update("UPDATE adms.employee_biometrics SET raw_payload='{\"BIODATA Pin\":\"990015\"}' WHERE employee_code='990015'");
$j = $drive($dst, $n);
$h->check($j->state === 'failed' && str_ends_with($j->last_result, 'source_is_biodata_format'), 'BIODATA template is not pushed as FINGERTMP');
$n = $approve('990016', 6, false, OTHER);
$other->users['990016'] = 'x';
$settle();
for ($i = 0; $i < 4; $i++) {
    $other->poll();
}
$h->check($other->wire === [] && $job($n)->state === 'pending_fp', 'terminal not on the list receives nothing');
$r = $other->reply(FingerprintReviewService::ledgerId($n, true), 0);
$h->check($r['status'] === 403 && $job($n)->state === 'pending_fp', 'forged ACK for it is rejected');

echo "8. Office loop test (TEST numbers only)\n";
$office->users['909092'] = 'TEST';
$office->prints['909092:2'] = Harness::template(7);
$office->emptyCode = -1;
$office->upload('909092', 2);
$settle();
$bio = EmployeeBiometric::query()->where('device_id', $id[OFFICE])->firstOrFail();
$http = app(FingerprintHttpDelivery::class);
try {
    $http->queueOffice($bio->id, '909093', 1);
    $h->check(false, 'unapproved source');
} catch (ValidationException) {
    $h->check(true, 'refused until the TEST finger is approved as a source');
}
$ref = OfficeFingerprintInbox::reference((object) ['device_id' => $bio->device_id, 'id' => $bio->id, 'employee_code' => $bio->employee_code,
    'template_index' => $bio->template_index, 'is_valid' => (int) $bio->is_valid, 'version_hash' => strtoupper(hash('sha256', $bio->template_data))]);
app(OfficeFingerprintInbox::class)->review($bio->id, $ref, 'source', 1);
try {
    $http->queueOffice($bio->id, '990001', 1);
    $h->check(false, 'employee number');
} catch (ValidationException) {
    $h->check(true, 'an employee number cannot be used as the target');
}
$office->punch('909092', '2026-12-23 07:00:00');
$people = fn () => (int) $db->selectOne('SELECT COUNT(*) c FROM adms.employees')->c;
$count = $people();
$n = $http->queueOffice($bio->id, '909093', 1);
$j = $drive($office, $n);
$verbs = array_values(array_map(fn ($w) => preg_replace('/^C:\d+:DATA (\w+ \w+) PIN=(\d+).*/s', '$1 $2', $w), preg_grep('/^C:/', $office->wire)));
$h->check($j->state === 'done' && $verbs === ['QUERY FINGERTMP 909092', 'QUERY FINGERTMP 909093', 'UPDATE USERINFO 909093', 'UPDATE FINGERTMP 909093', 'QUERY FINGERTMP 909093'],
    'calibrate, read, user, template, read: '.$j->last_result);
$h->check($office->prints['909093:2'] === $office->prints['909092:2'] && $office->prints['909092:2'] === Harness::template(7), 'copy matches and the original is unchanged');
$h->check((int) $db->selectOne('SELECT COUNT(*) c FROM dbo.Employee')->c === 30 && $people() === $count, 'no directory or employee record was created');

echo "9. Attendance and leakage\n";
foreach ([$src, $dst, $other] as $i => $t) {
    $h->check($t->punch('990002', '2026-12-23 08:0'.$i.':00')['status'] === 200, "punch accepted from {$t->serial}");
}
$h->check((int) $db->selectOne('SELECT COUNT(*) c FROM adms.attendance_logs')->c === 4, 'every punch stored exactly once');
$secrets = array_unique(array_merge(array_values($src->prints), array_values($dst->prints), array_values($office->prints)));
$logs = file_get_contents($h->dir.'/storage/logs/laravel.log').file_get_contents($h->dir.'/server.log')
    .json_encode($db->select('SELECT payload,parsed_data,error_message FROM adms.raw_logs')).json_encode($db->select('SELECT detail FROM adms.device_registry_events'));
$h->check(! array_filter($secrets, fn ($s) => str_contains(stripslashes($logs), substr($s, 40, 60))), 'no template bytes in application logs, raw logs or audit');

echo "10. Rollback\n";
$dst->users['990017'] = 'x';
$n = $approve('990017', 7);
$dst->emptyCode = 0;
$dst->poll();
$boot($base);
$count = count($dst->wire);
for ($i = 0; $i < 3; $i++) {
    $dst->poll();
}
$h->check(count($dst->wire) === $count && $job($n)->state === 'sent_fp', 'switch off mid-job: no further command');
$h->check($dst->punch('990002', '2026-12-23 09:00:00')['status'] === 200, 'attendance unaffected after rollback');

echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $f) {
    echo "  - $f\n";
}
exit($h->failures ? 1 : 0);
