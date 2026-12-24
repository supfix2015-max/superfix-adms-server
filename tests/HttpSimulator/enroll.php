<?php

/**
 * Enrollment from the admin page on terminals that only speak plain HTTP.
 * The page, its forms, CSRF, routes and the terminal protocol are the real ones.
 * Run: php tests/HttpSimulator/enroll.php
 */

use App\Models\EmployeeBiometric;
use App\Models\User;
use App\Services\EmployeeEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SqlServer;

require __DIR__.'/load.php';
$f = new F;
$h = $f->h;
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$all = implode(',', [F::SRC, F::DST, F::OFFICE]);
$on = ['ZKTECO_ENROLLMENT_DISPATCH' => 'true', 'ZKTECO_ENROLLMENT_HTTP' => 'true', 'ZKTECO_ENROLLMENT_SERIALS' => $all, 'SESSION_DRIVER' => 'file'];
$jar = [];
$page = function (string $method = 'GET', array $data = []) use (&$jar, $h) {
    $app = $h->app();
    Auth::guard()->setUser(User::query()->firstOrFail());
    if ($method === 'POST') {
        $data += ['_token' => $jar['token'] ?? '', 'confirm' => '1'];
    }
    $r = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($q = Request::create('https://at2.superfix.ae/admin/biometrics/enrollment', $method, $data, $jar['cookies'] ?? []));
    foreach ($r->headers->getCookies() as $c) {
        $jar['cookies'][$c->getName()] = $c->getValue();
    }
    $html = (string) $r->getContent();
    if (preg_match('/name="_token" value="([^"]+)"/', $html, $m)) {
        $jar['token'] = $m[1];
    }

    return (object) ['status' => $r->getStatusCode(), 'html' => $html, 'text' => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))), 'errors' => $q->hasSession() ? implode(' ', $q->session()->get('errors')?->all() ?? []) : ''];
};
$job = fn () => $f->db->selectOne('SELECT TOP 1 * FROM adms.employee_enrollments ORDER BY id DESC');
$jobs = fn () => (int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.employee_enrollments')->c;
$f->boot('off');
User::query()->create(['name' => 'Sim Admin', 'email' => 'sim@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true]);
[$src, $dst, $other, $office] = [$f->t[F::SRC], $f->t[F::DST], $f->t[F::OTHER], $f->t[F::OFFICE]];
foreach ([$src, $dst, $other, $office] as $t) {
    $t->handshake();
    $t->poll();
    foreach (['990010', '990011', '990012', '990013'] as $p) {
        $t->user($p, F::name($p), $p === '990011' ? 14 : 0);
    }
}
$src->prints['990010:6'] = Harness::template(1);
$src->upload('990010', 6);
$add = fn (string $badge, string $serial, int $finger, ?string $name = null) => $page('POST', ['action' => 'add_finger', 'badge' => $badge, 'person' => $name ?? F::name($badge), 'device' => $f->id[$serial], 'finger' => $finger]);

echo "\n[1] Switched off\n";
$p = $page();
$ok($p->status === 200 && str_contains($p->text, '0 / 4 terminals ready') && str_contains($p->text, 'Employee registration is disabled'), 'page says enrollment is off');
$r = $add('990010', F::SRC, 7);
$ok($jobs() === 0 && str_contains($r->errors, 'next poll'), 'a request is refused: '.$r->errors);
$f->boot('off', ['ZKTECO_ENROLLMENT_HTTP' => 'false'] + $on);
$src->poll();
$ok(str_contains($page()->text, '0 / 4 terminals ready'), 'without the HTTP switch a plain terminal is still not accepted');

echo "\n[2] Existing employee, one finger\n";
$f->boot('off', $on);
foreach ([$src, $dst, $other, $office] as $t) {
    $t->poll();
}
$p = $page('GET', ['lookup' => '990010']);
$ok(str_contains($p->text, '3 / 4 terminals ready'), 'only listed terminals are ready');
$ok(str_contains($p->text, '990010 · '.F::name('990010')) && str_contains($p->text, 'already stored: 6') && ! preg_match('~id="existing-finger".*?</select>~s', $p->html, $m) === false && ! str_contains($m[0], 'FID 6'), 'shows the name and offers only free fingers');
$before = [$dst->users, count($src->wire), count($other->wire), count($office->wire)];
$r = $add('990010', F::DST, 7);
$ok($r->status === 302 && $job()->state === 'queue_finger', 'queued');
$ok($src->poll() === null && $office->poll() === null && $other->poll() === null, 'no other terminal receives it');
$c = $dst->poll();
$ok($c === "ENROLL_FP PIN=990010\tFID=7\tRETRY=3\tOVERWRITE=0", 'the chosen terminal receives one prompt: '.json_encode($c));
$j = $job();
$stored = EmployeeBiometric::query()->where('device_id', $f->id[F::DST])->where('employee_code', '990010')->where('template_index', '7')->first();
$ok($j->state === 'received' && $stored && trim($j->version_hash) === strtoupper(hash('sha256', $dst->prints['990010:7'])), 'fingerprint stored and tied to the request');
$ok($dst->poll() === null && $dst->users === $before[0], 'nothing further is sent; names and privileges unchanged');
$p = $page();
$ok(str_contains($p->text, 'Fingerprint received and acknowledged') && str_contains($p->text, 'on this terminal only') && ! str_contains($p->text, 'Approve & Sync All Branches'), 'page shows the result and does not offer distribution');
$ok((int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.fingerprint_sync_reviews')->c === 0, 'no delivery job was created');

echo "\n[3] Refusals before anything is sent\n";
$n = $jobs();
$wire = fn () => array_sum(array_map(fn ($t) => count($t->wire), $f->t));
$w = $wire();
$ok(str_contains($add('990010', F::SRC, 6)->errors, 'already stored'), 'a stored finger cannot be asked for again');
$ok(str_contains($add('990010', F::SRC, 7)->errors, 'already stored'), 'also when another terminal has it');
$ok(str_contains($add('990011', F::SRC, 1, 'Somebody Else')->errors, 'name changed'), 'the confirmed name must still match');
$ok(str_contains($add('123456', F::SRC, 1, 'Nobody')->errors, 'No directory record'), 'unknown ID');
$ok(str_contains($add('990011', F::OTHER, 1)->errors, 'next poll'), 'terminal that is not listed');
$f->db->insert('INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES(?,?)', ['990012', 'Second Person']);
$ok(str_contains($page('GET', ['lookup' => '990012'])->text, 'conflict') && $add('990012', F::SRC, 1)->errors !== '', 'two people with one number');
$f->db->update("UPDATE adms.device_registry SET state='approved',attendance=1,fingerprints=1,enrollment=0 WHERE serial=?", [F::SRC]);
$ok(str_contains($add('990011', F::SRC, 1)->errors, 'next poll'), 'enrollment permission switched off for one terminal');
$f->db->update("UPDATE adms.device_registry SET state='inherited' WHERE serial=?", [F::SRC]);
foreach ($f->t as $t) {
    $t->poll();
}
$ok($jobs() === $n && $wire() === $w, 'no request and no command came out of any of these');

echo "\n[4] The terminal or the person does not cooperate\n";
$src->person = 'walk_away';
$add('990011', F::SRC, 1);
$src->poll();
$ok($job()->state === 'failed' && (int) $job()->ack_code === -4 && str_contains($page()->text, 'did not succeed'), 'error reply is shown as failed');
$src->person = 'ok';
unset($src->users['990013']);
$add('990013', F::SRC, 1);
$src->poll();
$ok($job()->state === 'failed' && ! isset($src->prints['990013:1']), 'employee missing on that terminal: failed');
$src->person = 'silent';
$add('990011', F::SRC, 1);
$src->poll();
$ok($job()->state === 'finger_sent' && $src->poll() === null, 'no reply: stays open, the prompt is not repeated');
$ok(str_contains($add('990010', F::SRC, 8)->errors, 'busy'), 'one request per terminal');
$ok(str_contains($add('990011', F::DST, 2)->errors, 'open request'), 'one request per employee');
$ok($src->punch('990010', '2026-12-24 08:00:00')['status'] === 200 && (int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.attendance_logs')->c === 1, 'attendance is received while a request is open');
$page('POST', ['action' => 'cancel', 'job' => $job()->id]);
$ok($job()->state === 'cancelled', 'can be cancelled');
$src->person = 'ok';
$add('990011', F::SRC, 1);
$src->poll();
$ok($job()->state === 'received' && $src->users['990011']['pri'] === 14, 'the next try works and an administrator keeps the privilege');
foreach (['ack_first' => 2, 'duplicate' => 3, 'lose_ack' => 4, 'lose_upload' => 5] as $fault => $finger) {
    $src->faults = [$fault];
    $add('990011', F::SRC, $finger);
    $src->poll();
    $state = $job()->state;
    $ok($state === ['ack_first' => 'received', 'duplicate' => 'received', 'lose_ack' => 'await_ack', 'lose_upload' => 'await_upload'][$fault], "$fault: $state");
    if ($state !== 'received') {
        $page('POST', ['action' => 'cancel', 'job' => $job()->id]);
    }
}
$add('990011', F::SRC, 6);
$f->db->update('UPDATE adms.employee_enrollments SET created_epoch=created_epoch-901 WHERE id=?', [$job()->id]);
$ok($src->poll() === null && str_contains($page()->text, 'Timed out'), 'an old request is never sent');

echo "\n[5] Who may receive a prompt\n";
$add('990011', F::DST, 7);
$dst->serial = F::SRC;
$ok(! str_contains((string) $dst->poll(), 'ENROLL_FP'), 'a request for one serial is not given to another serial');
$dst->serial = F::DST;
$raw = stream_socket_client('tcp://127.0.0.1:'.$h->port);
fwrite($raw, 'GET /iclock/getrequest?SN='.F::DST." HTTP/1.1\r\nHost: at2.superfix.ae\r\nConnection: close\r\nX-Forwarded-For: 203.0.113.20\r\n\r\n");
$ok(! str_contains(stream_get_contents($raw), 'ENROLL_FP') && $job()->state === 'queue_finger', 'not on the admin host');
$dst->poll();
$ok($job()->state === 'received', 'the right terminal then gets it');

echo "\n[6] New employee\n";
$new = fn (string $badge, string $name, string $serial) => $page('POST', ['action' => 'start', 'badge' => $badge, 'name' => $name, 'device' => $f->id[$serial], 'finger' => 6]);
$ok(str_contains($new('990010', 'Other Name', F::SRC)->errors, 'already in use'), 'an ID that exists is refused');
if (SqlServer::on()) {
    $new('880001', 'Fresh Person', F::SRC);
    $a = $src->poll();
    $b = $src->poll();
    $ok($a === "DATA UPDATE USERINFO PIN=880001\tName=Fresh Person\tPri=0" && $b === "ENROLL_FP PIN=880001\tFID=6\tRETRY=3\tOVERWRITE=0" && $job()->state === 'received', 'user, then finger: '.$job()->state);
    $ok((int) $f->db->selectOne("SELECT COUNT(*) c FROM dbo.Employee WHERE BadgeNumber='880001' AND NAME='Fresh Person'")->c === 1, 'one directory record');
    $add('880001', F::SRC, 7, 'Fresh Person');
    $src->poll();
    $ok($job()->state === 'received', 'a second finger for the same person');
    $people = fn (string $b) => (int) $f->db->selectOne('SELECT COUNT(*) c FROM dbo.Employee WHERE BadgeNumber=?', [$b])->c + (int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.employees WHERE employee_id=?', [$b])->c;
    $r = $new('880002', 'Office Person', F::OFFICE);
    $ok($job()->state === 'setup' && $office->poll() === null && $people('880002') === 0 && str_contains($r->errors, 'does not accept new employees'), 'office terminal before the database allows it: '.$r->errors);
    $new('880003', 'Second Person', F::OFFICE);
    $page('POST', ['action' => 'cancel', 'job' => $job()->id]);
    $ok($job()->state === 'cancelled', 'a request that stopped early can be cancelled');
    SqlServer::apply('docs/sql/office-enrollment-source.sql');
    SqlServer::apply('docs/sql/office-enrollment-source.sql');
    $first = (int) $f->db->selectOne("SELECT id FROM adms.employee_enrollments WHERE badge='880002'")->id;
    $page('POST', ['action' => 'resume', 'job' => $first]);
    [$a, $b] = [$office->poll(), $office->poll()];
    $j = $f->db->selectOne('SELECT * FROM adms.employee_enrollments WHERE id=?', [$first]);
    $ok($a === "DATA UPDATE USERINFO PIN=880002\tName=Office Person\tPri=0" && str_starts_with((string) $b, 'ENROLL_FP PIN=880002') && $j->state === 'received' && $people('880002') === 2, 'after the script the stopped request resumes and finishes: '.$j->state);
    $new('880003', 'Second Person', F::OFFICE);
    $office->poll();
    $office->poll();
    $ok($job()->badge === '880003' && $job()->state === 'received', 'the cancelled number can be used again');
    $ok($new('880003', 'Third Person', F::OFFICE)->errors !== '' && $people('880003') === 2, 'but not after the person exists');
    $refused = false;
    try {
        SqlServer::pdo('adms_attendance_writer', SqlServer::password('adms_attendance_writer'))->exec("EXEC adms.register_device_employee @badge='880004',@name='X',@serial='UNKNOWN1'");
    } catch (PDOException $e) {
        $refused = str_contains($e->getMessage(), 'Invalid device employee registration');
    }
    $ok($refused && $people('880004') === 0, 'the database still refuses any other unknown terminal');
} else {
    echo "  ----  creating a directory record needs the SQL Server procedure; run this suite with ADMS_SIM_SQLSRV\n";
}

echo "\n[7] Switched off again\n";
$add('990013', F::DST, 3);
$f->boot('off');
$w = $wire();
foreach ($f->t as $t) {
    $t->poll();
}
$ok($wire() === $w && $job()->state === 'queue_finger', 'an open request is not sent');
$ok($src->punch('990010', '2026-12-24 09:00:00')['status'] === 200, 'attendance unaffected');
$logs = stripslashes(file_get_contents($h->dir.'/storage/logs/laravel.log').file_get_contents($h->dir.'/server.log').json_encode($f->db->select('SELECT payload,parsed_data,error_message FROM adms.raw_logs')));
$ok(! array_filter(array_merge(...array_map(fn ($t) => array_values($t->prints), array_values($f->t))), fn ($s) => str_contains($logs, substr($s, 40, 60))), 'no template bytes in the logs');

echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
