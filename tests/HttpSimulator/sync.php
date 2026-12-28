<?php

/**
 * "Sync all devices": reads the terminals, shows what each one misses, approves everything, one terminal or single
 * names, and sends chosen people from the database. Includes a terminal that joins later.
 * Run: php tests/HttpSimulator/sync.php
 */

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Models\User;
use App\Services\FingerprintFleetSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/load.php';
const NEW_SN = 'SIMNEW0000001';
$f = new F;
$h = $f->h;
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$all = [F::SRC, F::DST, F::OTHER, NEW_SN];
$on = ['ZKTECO_FINGERPRINT_HTTP_SERIALS' => implode(',', $all), 'ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY_SERIALS' => implode(',', $all),
    'ZKTECO_FINGERPRINT_HTTP_PROOF' => 'direct', 'SESSION_DRIVER' => 'file', 'ZKTECO_FINGERPRINT_EXCLUDED_BADGES' => '990112'];
$jar = [];
$page = function (string $method = 'GET', array $data = []) use (&$jar, $h) {
    $app = $h->app();
    Auth::guard()->setUser(User::query()->firstOrFail());
    $data += $method === 'POST' ? ['_token' => $jar['token'] ?? ''] : [];
    $r = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($q = Request::create('https://at2.superfix.ae/admin/biometrics/sync', $method, $data, $jar['cookies'] ?? []));
    foreach ($r->headers->getCookies() as $c) {
        $jar['cookies'][$c->getName()] = $c->getValue();
    }
    $html = (string) $r->getContent();
    $jar['token'] = preg_match('/name="_token" value="([^"]+)"/', $html, $m) ? $m[1] : ($jar['token'] ?? '');
    $s = $q->hasSession() ? $q->session() : null;

    return (object) ['status' => $r->getStatusCode(), 'html' => $html, 'to' => $r->headers->get('Location'), 'text' => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))),
        'message' => (string) ($s?->get('success') ?? $s?->get('error')), 'errors' => implode(' ', $s?->get('errors')?->all() ?? [])];
};
/** Presses "Send all" of one terminal, or "Approve all". */
$approveAll = function (?int $device = null) use ($page) {
    $html = $page()->html;
    preg_match($device ? '/name="device" value="'.$device.'"><input type="hidden" name="stamp" value="(\w{64})"/' : '/name="stamp" value="(\w{64})">\s*<button class="btn btn-success" name="action" value="approve_all"/', $html, $m);

    return $page('POST', ['action' => 'approve_all', 'stamp' => $m[1] ?? str_repeat('0', 64)] + ($device ? ['device' => $device] : []));
};
$values = function (string $html, string $name, string $start) {
    preg_match_all('/name="'.$name.'\[\]" value="('.preg_quote($start, '/').'[^"]*)"/', $html, $m);

    return $m[1];
};
$f->boot('deliver', $on);
User::query()->create(['name' => 'Sim Admin', 'email' => 'sim@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true]);
[$src, $dst, $other] = [$f->t[F::SRC], $f->t[F::DST], $f->t[F::OTHER]];
unset($f->t[F::OFFICE]);
foreach ($f->t as $t) {
    $t->handshake();
    $t->poll();
    $t->reportsCounts = false;
    $t->emptyCode = -10;
    $t->noFinger = $t === $other ? null : 0;
}
$give = function (SimTerminal $t, int $pin, int $fid = 6, ?int $seed = null, int $pri = 0) {
    $t->user((string) $pin, F::name($pin), $pri);
    $t->prints["$pin:$fid"] = Harness::template($seed ?? $pin * 10 + $fid);
};
// Two people are known on all three terminals; the rest are spread.
foreach ([990101, 990102] as $pin) {
    foreach ([$src, $dst, $other] as $t) {
        $give($t, $pin);
        $t->upload((string) $pin, 6);
    }
}
foreach ([990103, 990104] as $pin) {
    $give($src, $pin);
    $src->upload((string) $pin, 6);
}
$give($other, 990105);             // never uploaded: only a read finds it
$give($other, 990106);
$give($src, 990107, 6, 1);         // two different fingerprints for one person
$give($dst, 990107, 6, 2);
$give($src, 990112);               // excluded
$src->user('880001', 'Nobody Known');
$src->prints['880001:0'] = Harness::template(3); // not in the directory
$dst->user('990104', 'Somebody Else');           // number used by another name
$f->settle();
$round = function (int $n = 1) use ($f) {
    for ($i = 0; $i < $n; $i++) {
        foreach ($f->t as $sn => $t) {
            $t->poll();
            $f->pass($sn, 20);
        }
    }
};
$open = fn () => (int) $f->db->selectOne("SELECT COUNT(*) c FROM adms.fingerprint_sync_reviews WHERE state IN ('pending_user','pending_fp','sent_user','sent_fp')")->c;
$finish = function (int $max = 200) use ($round, $open) {
    for ($i = 0; $i < $max && $open(); $i++) {
        $round();
    }
};
$state = fn (string $sn, string $pin, int $fid = 6) => $f->db->selectOne('SELECT TOP 1 * FROM adms.fingerprint_sync_reviews WHERE employee_code=? AND finger_slot=? AND target_serial=? ORDER BY id DESC', [$pin, $fid, $sn]);
$cell = fn (string $sn, string $pin, int $fid = 6) => app(FingerprintFleetSync::class)->snapshot()['people'][$pin]['slots'][$fid]['cells'][$f->id[$sn]][0] ?? null;
$stored = fn (string $sn) => EmployeeBiometric::query()->where('device_id', $f->id[$sn])->count();

echo "\n[1] Read all terminals and save what the database does not have\n";
$ok($page()->status === 200 && $f->id[F::OTHER] && $stored(F::OTHER) === 2, 'page opens; the database knows two fingers of the third terminal');
$r = $page('POST', ['action' => 'collect']);
$ok(str_contains($r->message, 'Reading 3 terminals'), $r->message);
$round();
$impostor = new SimTerminal(F::OTHER, $h->port, '198.51.100.66');
$impostor->user('990108', F::name(990108));
$impostor->prints['990108:6'] = Harness::template(666);
$impostor->upload('990108', 6);
$round(10);
$r = $page('POST', ['action' => 'save']);
$ok(str_contains($r->message, '1 were not saved') && ! EmployeeBiometric::query()->where('employee_code', '990108')->exists(), $r->message);
$ok($stored(F::OTHER) === 4 && $stored(F::SRC) === 7 && $stored(F::DST) === 3, 'every terminal\'s own fingers are in the database');
$row = EmployeeBiometric::query()->where('employee_code', '990105')->firstOrFail();
$live = EmployeeBiometric::query()->where('employee_code', '990101')->firstOrFail();
$ok($row->template_data === $other->prints['990105:6'] && $row->data_size === strlen($row->template_data) && $row->is_valid === true && ! str_contains(json_encode($row->raw_payload), substr($row->template_data, 50, 40))
    && $live->sync_key === EmployeeBiometric::syncKey($live->device_id, '990101', 'fingerprint', '6'), 'stored like a normal upload, under the same key');
$other->upload('990105', 6);
$ok(EmployeeBiometric::query()->where('employee_code', '990105')->count() === 1, 'a later upload updates that record instead of adding one');
$ok($page('POST', ['action' => 'save'])->message !== '' && $stored(F::SRC) === 7, 'saving twice adds nothing');

echo "\n[2] Comparison\n";
$p = $page();
$ok($cell(F::SRC, '990101') === 'present' && $cell(F::DST, '990103') === 'missing' && $cell(F::SRC, '990105') === 'missing', 'missing per terminal');
$held = $page('GET', ['tab' => 'held'])->text;
$ok(str_contains($held, 'Different fingerprints under the same finger') && str_contains($held, 'Excluded') && str_contains($held, 'No directory record'), 'conflicts, excluded and unknown numbers are on hold, with the reason');
$before = array_map(fn ($t) => [$t->users, $t->prints], $f->t);
$ok($page('POST', ['action' => 'approve_all', 'stamp' => str_repeat('0', 64)])->message !== '' && $open() === 0, 'approval of another list is refused');

echo "\n[3] One name on one terminal\n";
$html = $page()->html;
$one = $values($html, 'items', '990103|'.$f->id[F::DST].'|');
$ok(count($one) === 1, 'offered separately');
foreach ([$src, $dst, $other] as $t) {
    $t->writes = $t->wire = [];
}
$r = $page('POST', ['action' => 'approve_some', 'items' => $one]);
$ok($open() === 1 && str_starts_with($r->message, '1 fingerprint'), $r->message);
$finish();
$ok($state(F::DST, '990103')->state === 'done' && $dst->writes === [['USERINFO', '990103', false], ['FINGERTMP', '990103:6', false]] && $other->writes === [] && $cell(F::DST, '990103') === 'present', 'written, read back, nothing anywhere else');
$ok($page('POST', ['action' => 'approve_some', 'items' => $one])->message !== '' && $open() === 0, 'sending it again does nothing');

echo "\n[4] Approve all\n";
$r = $approveAll();
$ok($r->message === '7 fingerprint copies approved and waiting for their devices.' && $open() === 7, $r->message);
$ok($page()->status === 200 && str_contains($page()->text, 'Approve all · 0'), 'nothing is offered twice');
$finish(400);
$good = true;
foreach (['990103', '990104', '990105', '990106'] as $pin) {
    foreach ([F::SRC => $src, F::DST => $dst, F::OTHER => $other] as $sn => $t) {
        if ($pin === '990104' && $t === $dst) {
            continue;
        }
        $good = $good && ($t->prints["$pin:6"] ?? null) === Harness::template((int) $pin * 10 + 6) && $t->users[$pin]['name'] === F::name($pin);
    }
}
$ok($good && $open() === 0, 'all three terminals hold the same people now');
$ok($cell(F::DST, '990104') === 'conflict' && $dst->users['990104']['name'] === 'Somebody Else' && ! isset($dst->prints['990104:6']), 'a number with another name was left alone: '.$state(F::DST, '990104')->last_result);
$ok(! isset($other->prints['990107:6']) && ! isset($other->prints['990112:6']) && ! isset($other->prints['880001:0']), 'nothing on hold was sent');
$kept = true;
foreach ($f->t as $sn => $t) {
    $kept = $kept && array_intersect_key($t->users, $before[$sn][0]) === $before[$sn][0] && array_intersect_key($t->prints, $before[$sn][1]) === $before[$sn][1];
}
$ok($kept, 'nobody who was there before was changed');
$ok(str_contains($page()->html, 'held, number belongs to another name'), 'the page says why');
$dst->users['990104']['name'] = F::name(990104);
$page('POST', ['action' => 'approve_some', 'items' => $values($page()->html, 'items', '990104|'.$f->id[F::DST].'|')]);
$finish();
$ok($state(F::DST, '990104')->state === 'done' && $dst->prints['990104:6'] === $src->prints['990104:6'], 'corrected on the terminal, then sent by name');

echo "\n[5] A new terminal gets everything\n";
$f->db->insert('INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES(?,?)', [NEW_SN, 'Sim New']);
$f->id[NEW_SN] = (int) Device::query()->create(['name' => 'Sim New', 'serial_number' => NEW_SN, 'sn' => NEW_SN, 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => 'sim-new'])->id;
$new = $f->t[NEW_SN] = new SimTerminal(NEW_SN, $h->port, '203.0.113.50', '2.4.1');
$new->emptyCode = -10;
$new->noFinger = 0;
$new->handshake();
$new->poll();
$f->settle();
$ok(str_contains($page()->text, 'Enroll one finger on the terminal itself first') && $approveAll($f->id[NEW_SN])->message !== '' && $open() === 0, 'empty terminal: the page says what to do first and sends nothing');
$new->user('909099', 'TEST');
$new->prints['909099:0'] = Harness::template(4242);
$new->upload('909099', 0);
$p = $page('GET', ['device' => $f->id[NEW_SN]]);
$ok(str_contains($p->text, 'Send all · 6'), 'after one test finger all six people are offered');
$old = (int) $f->db->selectOne("SELECT TOP 1 id FROM adms.fingerprint_sync_reviews WHERE employee_code='990103' AND target_serial=?", [F::DST])->id;
$new->writes = [];
$r = $approveAll($f->id[NEW_SN]);
$ok(str_starts_with($r->message, '6 ') && $open() === 6, $r->message);
// The terminal is recognised and its way of answering learned first; then one finger is started.
$started = fn () => (int) $f->db->selectOne("SELECT COUNT(*) c FROM adms.fingerprint_sync_reviews WHERE target_serial=? AND last_result LIKE 'http:%'", [NEW_SN])->c;
for ($i = 0; $i < 40 && ! $started(); $i++) {
    $round();
}
$r = $page('POST', ['action' => 'stop', 'device' => $f->id[NEW_SN]]);
$ok(str_starts_with($r->message, '5 ') && $open() === 1, $r->message);
$ok(str_contains($page()->text, 'Send all · 5'), 'what was taken back is offered again');
$approveAll($f->id[NEW_SN]);
$ok($open() === 6, 'and can be approved again');
$new->faults = ['lose_upload', 'lose_ack', 'lose_command'];
$finish(600);
$ok($state(NEW_SN, '990101')->state === 'failed' && ! isset($new->users['990101']) && str_contains($page()->text, 'Send all · 1'), 'three lost messages in a row: that one failed without writing and is offered again');
$approveAll($f->id[NEW_SN]);
$finish();
$good = true;
foreach (range(990101, 990106) as $pin) {
    $good = $good && ($new->prints["$pin:6"] ?? null) === Harness::template($pin * 10 + 6) && $new->users[(string) $pin] === ['name' => F::name($pin), 'pri' => 0];
}
$ok($good && count($new->prints) === 7 && count($new->writes) === 12, 'all six people are on it, each written once');

echo "\n[6] Chosen people from the database\n";
$give($src, 990110, 2);
$give($src, 990110, 3);
$give($src, 990111, 1);
$src->upload('990110', 2);
$src->upload('990110', 3);
$src->upload('990111', 1);
$html = $page('GET', ['tab' => 'send'])->html;
$who = $values($html, 'people', '990110|');
$ok(count($who) === 1 && str_contains($html, '2 fingers'), 'the employee is listed once with both fingers');
$ok(str_contains($page('POST', ['action' => 'send', 'devices' => [$f->id[NEW_SN]]])->errors, 'Choose at least one employee'), 'nobody chosen: says so');
$ok(str_contains($page('POST', ['action' => 'send', 'people' => $who])->errors, 'Choose at least one device'), 'no terminal chosen: says so');
$r = $page('POST', ['action' => 'send', 'people' => $who, 'devices' => [$f->id[NEW_SN], $f->id[F::DST], $f->id[F::SRC]]]);
$ok(str_starts_with($r->message, '4 ') && $open() === 4, $r->message);
$finish();
$ok(isset($new->prints['990110:2'], $new->prints['990110:3'], $dst->prints['990110:2'], $dst->prints['990110:3']) && ! isset($other->prints['990110:2']) && ! isset($new->prints['990111:1']), 'only this employee, only on the chosen terminals');
$old = $page('GET', ['tab' => 'send'])->html;
$src->prints['990111:1'] = Harness::template(77);
$src->upload('990111', 1);
$ok(str_contains($page('POST', ['action' => 'send', 'people' => $values($old, 'people', '990111|'), 'devices' => [$f->id[F::DST]]])->message, 'changed') && $open() === 0, 'a fingerprint that changed meanwhile must be chosen again');

echo "\n[7] Approvals from before, long lists, permissions, switching off\n";
$old = $f->approve('990001', 1);
$f->db->update("UPDATE adms.fingerprint_sync_reviews SET created_at='2026-12-01 00:00:00' WHERE id=?", [$old]);
$round(3);
$ok($f->job($old)->state === 'pending_fp' && $cell(F::DST, '990001', 1) === 'missing', 'an approval from before the switch stays unsent and counts as missing');
$page('POST', ['action' => 'approve_some', 'items' => $values($page()->html, 'items', '990001|'.$f->id[F::DST].'|')]);
$finish();
$ok($f->job($old)->state === 'done' && isset($dst->prints['990001:1']), 'approved again, it is sent');
$sync = app(FingerprintFleetSync::class);
$plan = $sync->plan($sync->snapshot());
$run = $sync->begin($plan, 1);
$ok($sync->proceed($run, 2, 1) === null && $sync->proceed($run, 1, 0)['left'] === count($plan) && str_contains($page('GET', ['run' => $run])->text, 'Recording approvals: 0 of '.count($plan)), 'a long list shows its progress; another operator cannot continue it');
$r = $page('POST', ['action' => 'continue', 'run' => $run]);
$ok(str_contains($r->message, 'approved') && $open() === FingerprintFleetSync::copies($plan), 'and continues: '.$r->message);
$again = $page('POST', ['action' => 'continue', 'run' => $run]);
$ok($open() === FingerprintFleetSync::copies($plan), 'pressing continue again adds nothing');
$f->db->update("UPDATE adms.device_registry SET state='approved',attendance=1,fingerprints=1,enrollment=1,sync_out=0 WHERE serial=?", [F::OTHER]);
$ok($sync->snapshot()['devices'][$f->id[F::OTHER]]['blocker'] !== null && ! array_filter($sync->plan($sync->snapshot()), fn ($p) => in_array($f->id[F::OTHER], $p[4], true)), 'a terminal without the permission is never offered');
$f->db->update("UPDATE adms.device_registry SET sync_out=1 WHERE serial=?", [F::OTHER]);
$finish(400);
$f->boot('off', $on);
$ok(str_contains($page()->text, 'Not on the delivery list') && str_contains($page()->text, 'Approve all · 0'), 'delivery switched off: nothing can be approved');
$app = $h->app();
Auth::guard()->setUser(User::query()->firstOrFail());
$ok($app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create('https://at1.superfix.ae/admin/biometrics/sync'))->getStatusCode() !== 200, 'not available on the device host');

$secrets = array_unique(array_merge(...array_map(fn ($t) => array_values($t->prints), array_values($f->t))));
$files = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($h->dir.'/storage/framework/cache', FilesystemIterator::SKIP_DOTS)) as $file) {
    $files .= file_get_contents($file->getPathname());
}
$files .= stripslashes(file_get_contents($h->dir.'/storage/logs/laravel.log').$old);
$ok(! array_filter($secrets, fn ($s) => str_contains($files, substr($s, 40, 60))), 'no templates in the cache, the log or the page');

if ($to = getenv('ADMS_SIM_TSQL')) {
    copy($h->dir.'/tsql.log', $to);
}
echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
