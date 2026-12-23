<?php

/**
 * End-to-end simulation of plain-HTTP fingerprint delivery.
 * Real routes, middleware, services and TCP; synthetic people, random templates.
 * Run: php tests/HttpSimulator/run.php
 */

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Services\FingerprintHttpChannel;
use App\Services\OfficeFingerprintInbox;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/load.php';
$f = new F;
$h = $f->h;
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$pushes = fn (SimTerminal $t) => count($t->writes);

echo "0. Mode off\n";
$f->boot('off');
$dst = $f->dst();
$office = $f->t[F::OFFICE];
foreach ($f->t as $t) {
    $ok($t->handshake()['status'] === 200, "registration: {$t->serial} ({$t->version})");
    $t->poll();
}
// People and fingerprints already on the target, as the server knows them from normal uploads.
foreach ([61, 62, 63, 64] as $i) {
    $pin = (string) (990000 + $i);
    $dst->user($pin, F::name($i), $i === 61 ? 14 : 0);
    $dst->prints["$pin:0"] = Harness::template($i);
    $dst->upload($pin, 0);
}
$old = $f->approve('990001', 1);
$dst->poll();
$ok($dst->wire === [] && $f->job($old)->last_result === null, 'approved job is untouched');
$f->db->update("UPDATE adms.fingerprint_sync_reviews SET created_at='2026-12-01 00:00:00' WHERE id=?", [$old]);

echo "\n[4] Read check, separate from writing\n";
$f->boot('probe');
$n = $f->approve('990002', 2, true);
$f->settle();
$pass = $f->probe(F::DST);
$ok($pass !== null && $pass['read'] === 'exact' && $pass['users'] === 4 && $pass['empty'] === '0', 'passes: '.json_encode($pass));
$ok(array_unique(array_map(fn ($v) => explode(' ', $v)[0], $f->verbs($dst))) === ['QUERY'] && $dst->writes === [], 'the check sent read commands only: '.implode(', ', $f->verbs($dst)));
for ($i = 0; $i < 5; $i++) {
    $dst->poll();
    $f->pass(F::DST, 30);
}
$ok($dst->writes === [] && $f->job($n)->state === 'pending_user', 'in probe mode an approved delivery is not sent, even after a pass');
$ok(! str_contains(file_get_contents(__DIR__.'/../../app/Services/FingerprintHttpProbe.php'), 'DATA UPDATE'), 'the probe class contains no write command');
$f->boot('deliver');
$f->db->update("UPDATE adms.device_registry_events SET event_name='x' WHERE event_name='fp_http_probe_pass'");
$dst->poll();
$ok($f->reason(F::DST) === 'read_check_required' && $dst->writes === [], 'deliver mode without a passed check sends nothing');
foreach (['queryError' => [-1004, null, 'read_return_-1004'], 'reportsCounts' => [false, true, 'time_limit'], 'hiddenUsers' => [1, 0, 'roster_incomplete_4_of_5']] as $prop => [$bad, $good, $why]) {
    $dst->$prop = $bad;
    $r = $f->probe(F::DST, null, 110);
    $ok($r === null && $f->probeFailure(F::DST) === $why, "check fails for $prop: ".$f->probeFailure(F::DST));
    $dst->$prop = $good;
}
$dst->faults = ['lose_upload'];
$ok($f->probe(F::DST) === null && $f->probeFailure(F::DST) === 'no_template_received_read', 'lost upload in the check: inconclusive, not "unsupported"');
$ok($f->probe(F::DST) !== null, 'and passes when repeated');
$dst->firmware = 'Ver 9.0-sim';
$dst->poll();
$ok($f->reason(F::DST) === 'read_check_required', 'new firmware needs a new check');
$dst->firmware = 'Ver 8.0.4.3-sim';

echo "\n[1] Silence is never proof of an empty slot\n";
$dst->wire = $dst->writes = [];
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'done' && $j->last_result === 'http:verified:1:u:n:exact', 'new user: '.$j->last_result);
$ok($f->verbs($dst) === ['QUERY USERINFO', 'QUERY FINGERTMP', 'UPDATE USERINFO', 'UPDATE FINGERTMP', 'QUERY FINGERTMP'], 'order: '.implode(', ', $f->verbs($dst)));
$ok($dst->prints['990002:2'] === $f->t[F::SRC]->prints['990002:2'], 'terminal memory equals the source');
$ok($f->job($old)->state === 'pending_fp', 'approval older than NOT_BEFORE was not released');
// Existing user, occupied slot, and the upload that would reveal it is lost.
$dst->user('990003', F::name(3));
$dst->prints['990003:3'] = Harness::template(777);
$n = $f->approve('990003', 3);
$w = $pushes($dst);
$f->pass(F::DST, 900);
$dst->faults = ['', 'lose_upload'];
$j = $f->drive(F::DST, $n);
$ok($j->state === 'failed' && $f->note($j) === 'slot_not_proven_empty_run_full_read' && $pushes($dst) === $w, 'existing user without a full read: nothing sent, '.$f->note($j));
$ok($dst->prints['990003:3'] === Harness::template(777), 'the hidden template is intact');
$scan = function (SimTerminal $t) use ($f) {
    app(App\Services\FingerprintScan::class)->start(Device::query()->find($f->id[$t->serial]), 1, true);
    for ($i = 0; $i < 8; $i++) {
        $t->poll();
        $f->pass($t->serial, 30);
    }
};
$f->pass(F::DST, 90000);
$dst->faults = [];
$scan($dst);
$f->http()->retry($n, 1);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'conflict' && $f->note($j) === 'slot_holds_another_template' && $pushes($dst) === $w, 'after a full read the occupied slot is recognised: '.$f->note($j));
$dst->user('990004', F::name(4));
$f->pass(F::DST, 90000);
$dst->faults = ['lose_one_upload'];
$scan($dst);
$n = $f->approve('990004', 4);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'failed' && $pushes($dst) === $w, 'incomplete full read is not accepted: '.$f->note($j));
$f->pass(F::DST, 90000);
$scan($dst);
$f->http()->retry($n, 1);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'done' && $j->last_result === 'http:verified:2:f:n:exact', 'complete full read plus unchanged counts allows it: '.$j->last_result);

echo "\n[2] The user must be proven absent before USERINFO\n";
foreach ([
    ['990005', 'lose_one_upload', 0, true, 'roster_incomplete_'],
    ['990006', 'lose_upload', 0, true, 'roster_incomplete_0'],
    ['990007', '', 2, true, 'roster_incomplete_'],
    ['990008', '', 0, false, null],
] as [$pin, $fault, $hidden, $counts, $why]) {
    $f->pass(F::DST, 900);
    $dst->faults = $fault ? [$fault] : [];
    [$dst->hiddenUsers, $dst->reportsCounts] = [$hidden, $counts];
    $n = $f->approve($pin, 5, true);
    $w = $pushes($dst);
    $j = $f->drive(F::DST, $n, 30);
    $ok($pushes($dst) === $w && ($why === null ? $f->reason(F::DST) === 'counts_not_reported' : $j->state === 'failed' && str_starts_with($f->note($j), $why)),
        ($fault ?: ($hidden ? 'terminal reports more users than it lists' : 'terminal reports no counts')).': no write, '.($why ? $f->note($j) : 'waits, counts_not_reported'));
    if ($why === null) {
        $f->db->update("UPDATE adms.fingerprint_sync_reviews SET state='rejected' WHERE id=?", [$n]);
    }
}
[$dst->hiddenUsers, $dst->reportsCounts, $dst->faults] = [0, true, []];
$n = $f->approve('990009', 5);
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'failed' && $f->note($j) === 'user_missing_on_terminal' && ! isset($dst->users['990009']), 'missing user without approval to create one: '.$f->note($j));
// Somebody registers the same person on the terminal between the proof and the write.
$n = $f->approve('990010', 5, true);
$f->pass(F::DST, 900);
$dst->after = function (string $cmd, SimTerminal $t) {
    if (str_starts_with($cmd, 'DATA QUERY FINGERTMP')) {
        $t->user('990010', 'Local Name', 14);
        $t->after = null;
    }
};
$w = $pushes($dst);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'failed' && $f->note($j) === 'terminal_changed_since_proof' && $pushes($dst) === $w && $dst->users['990010'] === ['name' => 'Local Name', 'pri' => 14],
    'registered locally after the proof: '.$f->note($j));

echo "\n[3] Existing users are never changed\n";
$f->http()->retry($n, 1);
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'conflict' && $f->note($j) === 'number_belongs_to_another_name' && $dst->users['990010'] === ['name' => 'Local Name', 'pri' => 14], 'same number, other name: '.$f->note($j));
$dst->user('990011', F::name(11), 14);
$before = $dst->users;
$f->pass(F::DST, 90000);
$scan($dst);
$n = $f->approve('990011', 6, true);
$w = count(array_filter($dst->writes, fn ($x) => $x[0] === 'USERINFO'));
$j = $f->drive(F::DST, $n);
$ok($j->state === 'done' && $dst->users === $before && count(array_filter($dst->writes, fn ($x) => $x[0] === 'USERINFO')) === $w,
    'administrator with the same name keeps privilege 14, only the finger is added: '.$j->last_result);
$dst->user('0990012', F::name(12));
$n = $f->approve('990012', 6, true);
$f->pass(F::DST, 900);
$w = $pushes($dst);
$j = $f->drive(F::DST, $n);
$ok($pushes($dst) === $w && $j->state === 'failed', 'number stored with a leading zero counts as present: '.$f->note($j));

echo "\n[5] Late, repeated and lost replies\n";
$pin = 990013;
$expect = [
    // fault while: roster, slot read, user, template, read-back
    'lose_command' => ['failed', 'unknown', 'unknown', 'unknown', 'unknown'],
    'lose_ack' => ['failed', 'unknown', 'unknown', 'unknown', 'done'],
    'lose_upload' => ['failed', 'done', 'done', 'done', 'unknown'],
    'lose_both' => ['failed', 'unknown', 'unknown', 'unknown', 'unknown'],
    'ack_first' => ['done', 'done', 'done', 'done', 'done'],
    'duplicate' => ['done', 'done', 'done', 'done', 'done'],
];
foreach ($expect as $fault => $states) {
    foreach (['user list', 'slot read', 'user', 'template', 'read-back'] as $at => $stage) {
        $f->pass(F::DST, 900);
        $dst->faults = array_fill(0, 5, '');
        $dst->faults[$at] = $fault;
        $n = $f->approve((string) $pin, 7, true);
        $w = count(array_filter($dst->writes, fn ($x) => $x[0] === 'FINGERTMP'));
        $j = $f->drive(F::DST, $n);
        $sent = count(array_filter($dst->writes, fn ($x) => $x[0] === 'FINGERTMP')) - $w;
        $ok($j->state === $states[$at] && $sent <= 1 && ($j->state !== 'done' || $dst->prints["$pin:7"] === $f->t[F::SRC]->prints["$pin:7"]), "$fault at $stage: {$j->state}, ".$f->note($j).", templates sent $sent");
        $dst->faults = [];
        $pin++;
    }
}
// A reply or upload that arrives after the job was closed, and again during the next attempt.
$n = $f->approve('990044', 8, true);
$f->pass(F::DST, 900);
$dst->faults = ['', '', '', '', 'late_both'];
$j = $f->drive(F::DST, $n);
$closed = $j->last_result;
$dst->flush();
$ok($j->state === 'unknown' && $f->job($n)->last_result === $closed, 'read-back arriving after the deadline does not rewrite the result');
$j = $f->job($n);
$ok($f->refused(fn () => $f->http()->retry((int) $old, 1)) && $f->refused(fn () => $f->http()->retry($n, 0)), 'open jobs and anonymous retries are refused');
$n = $f->approve('990045', 8, true);
$f->pass(F::DST, 900);
$dst->faults = ['lose_ack'];
$f->drive(F::DST, $n);
$f->http()->retry($n, 1);
$f->pass(F::DST, 900);
$dst->poll();
$dst->reply(FingerprintHttpChannel::jobId($n, 1, 'ros'), 0);
$state = Illuminate\Support\Facades\Cache::store('file')->get('fp-http-roster:'.$f->id[F::DST]);
$ok($state['owner'] === "job:$n:2" && str_starts_with($f->job($n)->last_result, 'http:ros:2'), 'replies carry the attempt: a first-attempt ACK does not answer the second');
$ok($f->drive(F::DST, $n)->state === 'done', 'second attempt completes with its own proofs');
$dst->push = 'ack_only';
$n = $f->approve('990046', 8, true);
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'unknown' && $f->note($j) === 'no_template_received_rb', 'Return=0 without storage: '.$f->note($j).' (not reported as success, nor as proof of failure)');
$dst->push = 'corrupt';
$n = $f->approve('990047', 8, true);
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'unknown' && $f->note($j) === 'stored_template_differs', 'altered template: '.$f->note($j));
$dst->push = 'reject';
$n = $f->approve('990048', 8, true);
$f->pass(F::DST, 900);
$j = $f->drive(F::DST, $n);
$ok($j->state === 'failed' && $f->note($j) === 'fp_return_-9', 'rejected template: '.$f->note($j));
$dst->push = 'ok';
$n = $f->approve('990049', 8, true);
$f->pass(F::DST, 900);
$f->pass(F::DST, 0);
$multi = curl_multi_init();
$hs = [];
for ($i = 0; $i < 4; $i++) {
    $c = curl_init("http://127.0.0.1:{$h->port}/iclock/getrequest?SN=".F::DST.'&INFO='.urlencode($dst->info()));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: at1.superfix.ae', 'X-Forwarded-For: 203.0.113.20']]);
    curl_multi_add_handle($multi, $hs[] = $c);
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running);
$got = array_filter(array_map('curl_multi_getcontent', $hs), fn ($b) => str_starts_with((string) $b, 'C:'));
$ok(count($got) === 1, 'four simultaneous polls: exactly one command issued');
$f->db->update("UPDATE adms.fingerprint_sync_reviews SET state='rejected' WHERE id=?", [$n]);

echo "\n[7] Recipient checks and data protection\n";
$f->pass(F::DST, 900);
$n = $f->approve('990050', 9, true);
$spoof = new SimTerminal(F::DST, $h->port, '198.51.100.77');
$spoof->user('1', 'x');
$spoof->poll();
$ok($spoof->wire === [], 'same serial from another address receives nothing');
$dst->poll();
$ok($f->reason(F::DST) === 'serial_seen_from_two_addresses' && $f->job($n)->last_result === null, 'overlap freezes the serial');
$f->db->update('UPDATE adms.device_registry SET overlap_at=NULL');
$f->settle();
$liar = new SimTerminal(F::DST, $h->port, '203.0.113.20');
$liar->user('1', 'x');
$w = count($liar->wire);
for ($i = 0; $i < 12; $i++) {
    $liar->poll();
    $f->pass(F::DST, 30);
}
$ok($liar->writes === [] && $f->note($f->job($n)) === 'recipient_not_recognised', 'right serial and address but an unknown user list: '.$f->note($f->job($n)));
$f->http()->retry($n, 1);
$f->pass(F::DST, 900);
$dst->after = function (string $cmd, SimTerminal $t) {
    if (str_starts_with($cmd, 'DATA QUERY FINGERTMP')) {
        $t->ip = '203.0.113.99';
        $t->after = null;
    }
};
$w = $pushes($dst);
$f->drive(F::DST, $n, 6);
$ok($pushes($dst) === $w, 'address changes between proof and delivery: nothing sent, '.$f->reason(F::DST));
$dst->ip = '203.0.113.20';
$f->db->update('UPDATE adms.device_registry SET overlap_at=NULL,last_ip=? WHERE serial=?', [$dst->ip, F::DST]);
$f->settle();
$dst->after = null;
$f->db->update("UPDATE adms.fingerprint_sync_reviews SET state='rejected' WHERE target_device_id=? AND (state LIKE 'pending%' OR state LIKE 'sent%')", [$f->id[F::DST]]);
$private = new SimTerminal(F::DST, $h->port, '10.0.0.5');
$private->poll();
$ok($private->wire === [] , 'a private (proxy) address is not a terminal');
$f->db->update('UPDATE adms.device_registry SET overlap_at=NULL,last_ip=? WHERE serial=?', [$dst->ip, F::DST]);
$f->settle();
$dst->algorithm = '9';
$dst->poll();
$n = $f->approve('990051', 4, true);
$f->pass(F::DST, 900);
$w = $pushes($dst);
$j = $f->drive(F::DST, $n);
$ok($f->note($j) === 'algorithm_mismatch' && $pushes($dst) === $w, 'different fingerprint algorithm: '.$f->note($j));
$dst->algorithm = '10';
$dst->poll();
$n = $f->approve('990052', 5, true);
$f->db->update("UPDATE adms.employee_biometrics SET raw_payload='{\"BIODATA Pin\":\"990052\"}' WHERE employee_code='990052'");
$ok($f->note($f->drive(F::DST, $n)) === 'source_is_biodata_format', 'BIODATA template is not sent as FINGERTMP');
$other = $f->t[F::OTHER];
$n = $f->approve('990053', 6, true, F::OTHER);
$f->settle();
for ($i = 0; $i < 4; $i++) {
    $other->poll();
}
$r = $other->reply(FingerprintHttpChannel::jobId($n, 1, 'fp'), 0);
$ok($other->wire === [] && $r['status'] === 403 && $f->job($n)->state === 'pending_user', 'unlisted terminal gets nothing and its forged ACK is refused');

echo "\n[8] Office loop with TEST numbers\n";
foreach (['909092', '700001', '700002'] as $i => $p) {
    $office->user($p, $i ? 'Office '.$i : 'TEST');
    $office->prints["$p:2"] = Harness::template(900 + $i);
    $office->upload($p, 2);
}
$office->emptyCode = -1;
$office->punch('909092', '2026-12-23 07:00:00');
$f->settle();
$bio = EmployeeBiometric::query()->where('device_id', $f->id[F::OFFICE])->where('employee_code', '909092')->firstOrFail();
$ref = OfficeFingerprintInbox::reference((object) ['device_id' => $bio->device_id, 'id' => $bio->id, 'employee_code' => $bio->employee_code,
    'template_index' => $bio->template_index, 'is_valid' => (int) $bio->is_valid, 'version_hash' => strtoupper(hash('sha256', $bio->template_data))]);
app(OfficeFingerprintInbox::class)->review((int) $bio->id, $ref, 'source', 1);
$ok($f->refused(fn () => $f->http()->queueOffice((int) $bio->id, '909093', 1)), 'refused before the read check');
$pass = $f->probe(F::OFFICE, (int) $bio->id);
$ok($pass !== null && $pass['empty'] === '-1' && $office->writes === [], 'office read check: '.json_encode($pass));
$ok($f->refused(fn () => $f->http()->queueOffice((int) $bio->id, '990001', 1)), 'an employee number cannot be the target');
$people = fn () => [(int) $f->db->selectOne('SELECT COUNT(*) c FROM dbo.Employee')->c, (int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.employees')->c, (int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.employee_registration_requests')->c];
$count = $people();
$n = $f->http()->queueOffice((int) $bio->id, '909093', 1);
$f->pass(F::OFFICE, 900);
$j = $f->drive(F::OFFICE, $n);
$ok($j->state === 'done' && $office->prints['909093:2'] === $office->prints['909092:2'] && $office->writes === [['USERINFO', '909093', false], ['FINGERTMP', '909093:2', false]], 'copied and verified: '.$j->last_result);
$ok($people() === $count, 'no directory, employee or registration record was created');

echo "\n[9] Attendance, leakage, rollback\n";
foreach ([F::SRC, F::DST, F::OTHER] as $i => $sn) {
    $ok($f->t[$sn]->punch('990002', '2026-12-23 08:0'.$i.':00')['status'] === 200, "punch accepted from $sn");
}
$ok((int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.attendance_logs')->c === 4, 'every punch stored exactly once');
$secrets = array_unique(array_merge(...array_map(fn ($t) => array_values($t->prints), array_values($f->t))));
$logs = stripslashes(file_get_contents($h->dir.'/storage/logs/laravel.log').file_get_contents($h->dir.'/server.log')
    .json_encode($f->db->select('SELECT payload,parsed_data,error_message FROM adms.raw_logs')).json_encode($f->db->select('SELECT detail FROM adms.device_registry_events'))
    .json_encode($f->db->select('SELECT last_result FROM adms.fingerprint_sync_reviews')));
$ok(! array_filter($secrets, fn ($s) => str_contains($logs, substr($s, 40, 60))), 'no template bytes in logs, raw log or audit');
$ok(! str_contains($logs, 'SIMSECRET') && ! str_contains($logs, 'Local Name'), 'no terminal passwords or names from the user lists in the logs');
$cache = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($h->dir.'/storage/framework/cache', FilesystemIterator::SKIP_DOTS)) as $file) {
    $cache .= file_get_contents($file->getPathname());
}
$ok(! str_contains($cache, 'SIMSECRET') && ! str_contains($cache, 'Local Name') && ! array_filter($secrets, fn ($s) => str_contains($cache, substr($s, 40, 60))), 'none of them in the cache files either');
$n = $f->approve('990054', 7, true);
$f->pass(F::DST, 900);
$dst->poll();
$f->boot('off');
$count = count($dst->wire);
for ($i = 0; $i < 3; $i++) {
    $dst->poll();
}
$ok(count($dst->wire) === $count && $f->job($n)->state === 'sent_fp', 'switched off mid-job: no further command');
$ok($dst->punch('990002', '2026-12-23 09:00:00')['status'] === 200, 'attendance unaffected');

if ($to = getenv('ADMS_SIM_TSQL')) {
    copy($h->dir.'/tsql.log', $to);
}
echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
