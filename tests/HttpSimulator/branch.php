<?php

/**
 * Distribution of an enrolled finger to branch terminals over plain HTTP, without anybody punching.
 * The terminals never report their counts here, one changes its address with every request, and an
 * impostor that only knows a serial number polls next to the real terminals.
 * Run: php tests/HttpSimulator/branch.php
 */

use App\Models\EmployeeBiometric;
use App\Models\User;
use App\Services\FingerprintHttpDelivery;
use App\Services\TerminalAnswers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/load.php';
$f = new F;
$h = $f->h;
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$all = implode(',', [F::SRC, F::DST, F::OTHER, F::OFFICE]);
$on = ['ZKTECO_ENROLLMENT_DISPATCH' => 'true', 'ZKTECO_ENROLLMENT_HTTP' => 'true', 'ZKTECO_ENROLLMENT_SERIALS' => $all, 'ZKTECO_FINGERPRINT_HTTP_SERIALS' => $all,
    'ZKTECO_FINGERPRINT_HTTP_PROOF' => 'direct', 'SESSION_DRIVER' => 'file'];
$jar = [];
$page = function (string $method = 'GET', array $data = []) use (&$jar, $h) {
    $app = $h->app();
    Auth::guard()->setUser(User::query()->firstOrFail());
    $data += $method === 'POST' ? ['_token' => $jar['token'] ?? '', 'confirm' => '1'] : [];
    $r = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($q = Request::create('https://at2.superfix.ae/admin/biometrics/enrollment', $method, $data, $jar['cookies'] ?? []));
    foreach ($r->headers->getCookies() as $c) {
        $jar['cookies'][$c->getName()] = $c->getValue();
    }
    $html = (string) $r->getContent();
    $jar['token'] = preg_match('/name="_token" value="([^"]+)"/', $html, $m) ? $m[1] : ($jar['token'] ?? '');

    return (object) ['status' => $r->getStatusCode(), 'html' => $html, 'text' => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))), 'errors' => $q->hasSession() ? implode(' ', $q->session()->get('errors')?->all() ?? []) : ''];
};
$f->boot('off', $on);
User::query()->create(['name' => 'Sim Admin', 'email' => 'sim@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true]);
[$src, $dst, $other, $office] = [$f->t[F::SRC], $f->t[F::DST], $f->t[F::OTHER], $f->t[F::OFFICE]];
$branches = [F::SRC => $src, F::DST => $dst, F::OTHER => $other];
$slots = $rows = [];
foreach ($f->t as $sn => $t) {
    $t->handshake();
    $t->poll();
    $t->reportsCounts = false;
    $t->emptyCode = -10;
    // A real UA300 says "0" about a finger that somebody does not have, exactly as about one that it then uploads.
    $t->noFinger = $t === $other ? null : 0;
    foreach (range(101, 112) as $i) {
        $pin = (string) (990000 + $i);
        $t->user($pin, F::name($i), $i === 105 ? 14 : 0);
        $t->prints["$pin:6"] = Harness::template($i);
    }
}
// As in production: one branch uploaded its templates, the saved comparison says the others hold the same versions.
foreach (range(101, 112) as $i) {
    $src->upload((string) (990000 + $i), 6);
    foreach ($branches as $sn => $t) {
        $slots[(990000 + $i).':6'][$f->id[$sn]] = 1;
    }
}
$digest = str_repeat('a', 64);
$f->db->insert('INSERT INTO adms.fingerprint_inventory_reports(archive_digest,captured_at,encrypted_index) VALUES(?,?,?)', [$digest, time(),
    app('encrypter')->encryptString(json_encode(['branches' => array_fill_keys(array_map(fn ($sn) => $f->id[$sn], array_keys($branches)), ['name' => 'x', 'received' => 12]), 'slots' => $slots, 'counts' => [], 'last' => 0, 'digest' => $digest]))]);
foreach (['990020', '990021', '990022', '990023', '990024', '990025', '990026', '990027', '990028'] as $p) {
    $office->user($p, F::name($p));
}
$old = $f->approve('990001', 1);
$f->db->update("UPDATE adms.fingerprint_sync_reviews SET created_at='2026-12-01 00:00:00' WHERE id=?", [$old]);
$f->settle();

$impostor = new SimTerminal(F::DST, 0, '198.51.100.66');
$flip = 0;
/** Everybody polls. The real target terminal leaves through one of two lines, chosen per request. */
$round = function (int $n = 1, bool $attack = true) use ($f, $dst, $impostor, &$flip) {
    $impostor->port = $f->h->port;
    for ($i = 0; $i < $n; $i++) {
        foreach ($f->t as $sn => $t) {
            if ($t === $dst) {
                $dst->ip = $flip++ % 2 ? '203.0.113.21' : '203.0.113.20';
            }
            $t->poll();
            if ($t === $dst && $attack) {
                $impostor->poll();
            }
            $f->pass($sn, 20);
        }
    }
};
$job = fn () => $f->db->selectOne('SELECT TOP 1 * FROM adms.employee_enrollments ORDER BY id DESC');
$enroll = function (string $pin, int $finger = 0) use ($page, $f, $round, $job) {
    $round();
    $page('POST', ['action' => 'add_finger', 'badge' => $pin, 'person' => F::name($pin), 'device' => $f->id[F::OFFICE], 'finger' => $finger]);
    $round();

    return $job();
};
$approve = function (object $j, ?int $only = null) use ($page) {
    $html = $page('GET', ['job' => $j->id])->html;
    preg_match('/name="stamp" value="([^"]+)"/', $html, $m);

    return $page('POST', ['action' => 'approve', 'job' => $j->id, 'stamp' => $m[1] ?? str_repeat('0', 64)] + ($only ? ['only' => $only] : []));
};
$state = fn (string $sn, string $pin) => $f->db->selectOne('SELECT TOP 1 * FROM adms.fingerprint_sync_reviews WHERE employee_code=? AND target_serial=? ORDER BY id DESC', [$pin, $sn]);
$open = fn () => (int) $f->db->selectOne("SELECT COUNT(*) c FROM adms.fingerprint_sync_reviews WHERE id<>? AND state IN ('pending_user','pending_fp','sent_user','sent_fp')", [$old])->c;
$finish = function (int $max = 60) use ($round, $open) {
    for ($i = 0; $i < $max && $open(); $i++) {
        $round();
    }

    return $i;
};
$clear = function () use ($f, $impostor) {
    foreach ([...array_values($f->t), $impostor] as $t) {
        $t->wire = $t->writes = [];
    }
};

echo "\n[1] Not switched on\n";
$j = $enroll('990020');
$ok($j->state === 'received' && str_contains($page()->text, 'No other branch can receive it') && ! str_contains($page()->text, 'Send to branches'), 'enrolled at the office, no distribution offered');
$f->boot('deliver', ['ZKTECO_FINGERPRINT_HTTP_PROOF' => 'roster'] + $on);
$round(2);
$ok(! str_contains($page()->text, 'Send to branches'), 'nor with the older kind of proof');

echo "\n[2] First distribution, nobody punches\n";
$f->boot('deliver', $on);
$round();
$clear();
$round(3);
$ok(array_sum(array_map(fn ($t) => count($t->wire), $f->t)) === 0 && $impostor->wire === [], 'with nothing to deliver no terminal is asked anything');
$p = $page();
$ok(str_contains($p->text, '3 eligible branches') && str_contains($p->text, 'Send to branches'), 'three branches offered');
$approve($j);
$ok($open() === 3 && str_contains($page()->text, '0 / 3 branches have this finger') && str_contains($page()->text, 'Nobody has to punch'), 'queued, progress shown');
$before = array_map(fn ($t) => [$t->users, $t->prints], $branches);
$n = $finish();
$good = true;
foreach ($branches as $sn => $t) {
    $good = $good && $state($sn, '990020')->state === 'done' && $t->prints['990020:0'] === $office->prints['990020:0'] && $t->users['990020'] === ['name' => F::name('990020'), 'pri' => 0]
        && $t->writes === [['USERINFO', '990020', false], ['FINGERTMP', '990020:0', false]]
        && array_intersect_key($t->users, $before[$sn][0]) === $before[$sn][0] && array_intersect_key($t->prints, $before[$sn][1]) === $before[$sn][1];
}
$ok($good, "on all three branches after $n rounds: one user and one finger each, everybody else untouched");
$ok(str_contains($page()->text, '3 / 3 branches have this finger') && str_contains($page()->text, 'read back and identical'), 'page: 3 / 3');
$verbs = array_merge(...array_map(fn ($t) => $t->wire, array_values($branches)));
$ok(! array_filter($verbs, fn ($c) => preg_match('/DATA QUERY (USERINFO|FINGERTMP)\s*$/', $c)), 'no terminal was asked for its complete lists');
$most = max(array_map(fn ($t) => count($t->wire), $branches));
$ok($most <= 13, "at most $most commands per terminal, the first time included");
$ok($impostor->writes === [] && ! array_filter($impostor->wire, fn ($c) => ! str_contains($c, 'DATA QUERY FINGERTMP')) && count($impostor->wire) > 0, 'the impostor got '.count($impostor->wire).' questions and never a name or a template');
$ok($f->job($old)->state === 'pending_fp' && $f->job($old)->last_result === null, 'an approval from before the switch was not released');
$clear();

echo "\n[3] The next one is shorter\n";
$j = $enroll('990021', 3);
$clear();
$approve($j);
$n = $finish();
$ok($open() === 0 && $src->prints['990021:3'] === $office->prints['990021:3'] && count($src->wire) === 7, "$n rounds, ".count($src->wire).' commands: '.implode(', ', $f->verbs($src)));

$office->user('990051', F::name('990051'));
$j = $enroll('990051', 3);
$clear();
$approve($j, $f->id[F::DST]);
$finish();
$ok($state(F::DST, '990051')->state === 'done' && $src->wire === [] && $other->wire === [] && str_contains($page()->text, '1 / 1 branches') && str_contains($page()->text, '2 eligible branches'), 'one branch first, the other two stay available');
$approve($j);
$finish();
$ok($state(F::SRC, '990051')->state === 'done' && $state(F::OTHER, '990051')->state === 'done' && str_contains($page()->text, '3 / 3 branches'), 'then the rest');
unset($office->users['990051'], $office->prints['990051:3']);
$copy = $dst->prints['990051:3'];
$page('POST', ['action' => 'restore', 'job' => $j->id]);
$finish();
$ok(($office->prints['990051:3'] ?? null) === $copy, 'sending it back to the office terminal needs no punch either');

echo "\n[4] What is already on the terminal wins\n";
$src->user('990022', F::name('990022'), 14);
$dst->user('990022', 'Somebody Else');
$other->user('990022', substr(F::name('990022').' With A Very Long Name', 0, 24));
$f->db->update('UPDATE dbo.Employee SET NAME=? WHERE BadgeNumber=?', [F::name('990022').' With A Very Long Name', '990022']);
$office->user('990022', F::name('990022').' With A Very Long Name');
$round();
$page('POST', ['action' => 'add_finger', 'badge' => '990022', 'person' => F::name('990022').' With A Very Long Name', 'device' => $f->id[F::OFFICE], 'finger' => 1]);
$round();
$src->users['990022']['name'] = '';
$clear();
$approve($job());
$finish();
$ok($state(F::SRC, '990022')->state === 'done' && $src->writes === [['FINGERTMP', '990022:1', false]] && $src->users['990022']['pri'] === 14, 'existing employee without a name: only the finger, the privilege stays');
$ok($state(F::DST, '990022')->state === 'conflict' && $dst->writes === [] && $dst->users['990022']['name'] === 'Somebody Else', 'number of somebody else: '.$state(F::DST, '990022')->last_result);
$ok($state(F::OTHER, '990022')->state === 'done' && $other->writes === [['FINGERTMP', '990022:1', false]], 'name cut off by the terminal is the same person');
$ok(str_contains($page()->text, '2 / 3 branches') && str_contains($page()->text, 'number belongs to another name'), 'page names the reason');
$src->user('990023', F::name('990023'));
$src->prints['990023:2'] = Harness::template(888);
$j = $enroll('990023', 2);
$dst->user('990023', F::name('990023'));
$dst->prints['990023:2'] = $office->prints['990023:2'];
$clear();
$approve($j);
$finish();
$ok($state(F::SRC, '990023')->state === 'conflict' && $src->prints['990023:2'] === Harness::template(888) && $src->writes === [], 'finger slot holds something else: '.$state(F::SRC, '990023')->last_result);
$ok($state(F::DST, '990023')->state === 'already_present' && $dst->writes === [], 'same finger already there: '.$state(F::DST, '990023')->last_result);

echo "\n[5] Lost and late messages\n";
$i = 0;
foreach (['lose_upload', 'lose_ack', 'lose_command', 'lose_both', 'ack_first', 'duplicate'] as $fault) {
    $pin = (string) (990030 + $i++);
    $office->user($pin, F::name($pin));
    // On one branch the employee exists as an administrator: a lost answer must never turn into a new user record.
    $src->user($pin, F::name($pin), 14);
    $j = $enroll($pin, 4);
    $clear();
    $src->faults = [$fault];
    $dst->faults = ['', $fault];
    $other->faults = ['', '', $fault];
    $approve($j);
    $finish(120);
    $left = array_filter(array_keys($branches), fn ($sn) => $state($sn, $pin)->state !== 'done');
    foreach ($left as $sn) {
        $branches[$sn]->faults = [];
    }
    $first = implode(',', array_map(fn ($sn) => $state($sn, $pin)->state, array_keys($branches)));
    if ($left) {
        $page('POST', ['action' => 'retry_branches', 'job' => $j->id]);
        $finish(120);
    }
    $ok(count(array_filter(array_keys($branches), fn ($sn) => $state($sn, $pin)->state === 'done')) === 3 && $src->users[$pin]['pri'] === 14 && ! array_filter($src->writes, fn ($w) => $w[0] === 'USERINFO'), "$fault: $first".($left ? ', finished with the retry button' : ''));
}

// The terminal sends its answer long after it said "done". By then the server had concluded that nobody is there.
$pin = '990060';
$office->user($pin, F::name($pin));
$src->user($pin, F::name($pin), 14);
$j = $enroll($pin, 4);
$clear();
$src->faults = ['late_upload', '', 'late_upload'];
$approve($j, $f->id[F::SRC]);
$phases = [];
for ($i = 0; $i < 90 && $open(); $i++) {
    $round();
    $phases[] = $p = FingerprintHttpDelivery::tag($state(F::SRC, $pin)->last_result)['phase'];
    if (in_array($p, ['pre', 'clear'], true) && $src->held) {
        $src->flush();
    }
}
$ok(in_array('pre', $phases, true) && $state(F::SRC, $pin)->state === 'done' && $src->users[$pin]['pri'] === 14 && $src->writes === [['FINGERTMP', "$pin:4", false]], 'an answer that comes too late still prevents a new user record: '.implode(' ', array_unique($phases)));
$pin = '990061';
$office->user($pin, F::name($pin));
$j = $enroll($pin, 4);
$clear();
$keep = $src->users;
$src->users = [];
$approve($j, $f->id[F::SRC]);
$finish(120);
$ok($state(F::SRC, $pin)->state === 'failed' && $src->writes === [], 'a control question without an answer: nothing is written, '.$state(F::SRC, $pin)->last_result);
$src->users = $keep;

echo "\n[6] Terminals that cannot be trusted or understood\n";
$ident = fn (string $sn) => Cache::store('file')->forget('fp-http-identity:'.$f->id[$sn]);
$j = $enroll('990024', 5);
$ident(F::SRC);
$keep = $src->prints;
$src->prints = [];
$clear();
$approve($j);
$finish(40);
$ok($state(F::SRC, '990024')->state === 'pending_user' && $src->writes === [] && str_contains($page()->text, 'terminal not recognised'), 'returns none of its known fingerprints: nothing is written, page says why');
$ok($state(F::DST, '990024')->state === 'done' && $state(F::OTHER, '990024')->state === 'done', 'the other branches are not held up');
$src->prints = $keep;
$f->pass(F::SRC, 3700);
$finish();
$ok($state(F::SRC, '990024')->state === 'done', 'an hour later it is asked again and finishes');
$learn = fn () => $f->db->update("UPDATE adms.device_registry_events SET event_name='x' WHERE event_name LIKE 'fp_http_answers%'");
$learn();
$src->nobody = -10;
$dst->ignoresPin = true;
$j = $enroll('990025', 5);
$dst->user('990025', F::name('990025'), 14);
$clear();
$approve($j);
$finish(80);
$ok($state(F::SRC, '990025')->state === 'done' && ! array_filter($src->wire, fn ($c) => substr_count($c, 'PIN=990025') && str_contains($c, 'QUERY USERINFO')) === false
    && count(array_filter($src->wire, fn ($c) => str_contains($c, 'QUERY USERINFO PIN=990025'))) === 1, 'firmware with its own code for "not here" is asked once: '.$state(F::SRC, '990025')->last_result);
$ok($state(F::DST, '990025')->state === 'done' && $dst->writes === [['FINGERTMP', '990025:5', false]] && $dst->users['990025']['pri'] === 14, 'lists everybody: enough for an employee who is on it');
$ok($state(F::OTHER, '990025')->state === 'done', 'third branch as usual');
[$src->nobody, $dst->ignoresPin] = [0, false];
$learn();

echo "\n[7] Empty finger of somebody who is there: \"0\" and silence\n";
$phase = fn (string $pin) => FingerprintHttpDelivery::tag($state(F::SRC, $pin)?->last_result) ?? ['phase' => ''];
$add = function (string $pin, ?string $print = null, bool $known = false) use ($f, $office, $src, $enroll, $clear, $page, $approve) {
    $office->user($pin, F::name($pin));
    $src->user($pin, F::name($pin), 14);
    unset($src->prints["$pin:5"]);
    if ($print !== null) {
        $src->prints["$pin:5"] = $print;
    }
    $j = $enroll($pin, 5);
    $clear();
    $approve($j, $f->id[F::SRC]);
};
$mine = fn (string $pin) => array_values(array_filter($src->wire, fn ($c) => str_contains($c, 'QUERY FINGERTMP') && str_contains($c, "PIN=$pin\t")));
$add('990050');
$finish(80);
$asked = array_values(array_filter($src->wire, fn ($c) => str_contains($c, 'FINGERTMP')));
$ok($state(F::SRC, '990050')->state === 'done' && $src->writes === [['FINGERTMP', '990050:5', false]] && $src->users['990050']['pri'] === 14, 'empty: only the finger is written, '.$state(F::SRC, '990050')->last_result);
$tail = array_slice(array_map(fn ($c) => preg_match('/PIN=990050\t/', $c) ? 'own' : 'known', $asked), -5);
$ok($tail === ['own', 'known', 'own', 'own', 'own'], 'asked, a known finger arrives, asked again, written, read back: '.implode(' ', $tail));

// Somebody else's print is there, and exactly the answers that would show it get lost.
foreach ([1 => [1, 0], 2 => [1, 1], 3 => [2, 1]] as $n => [$own, $known]) {
    $pin = (string) (990050 + $n);
    $add($pin, Harness::template(7000 + $n));
    $src->silent = function (string $c) use ($pin, &$own, &$known) {
        return str_contains($c, 'QUERY FINGERTMP') && (str_contains($c, "PIN=$pin\t") ? $own-- > 0 : $known-- > 0);
    };
    $label = "$own for this finger, $known for the known one";
    $finish(250);
    $src->silent = null;
    $ok($state(F::SRC, $pin)->state === 'conflict' && $src->writes === [] && $src->prints["$pin:5"] === Harness::template(7000 + $n), "used, lost uploads: $label: ".$state(F::SRC, $pin)->last_result);
}
$pin = '990056';
$add($pin, Harness::template(7006));
$src->silent = fn (string $c) => str_contains($c, 'QUERY FINGERTMP') && ! str_contains($phase($pin)['phase'], 'ask');
$finish(250);
$src->silent = null;
$ok(in_array($state(F::SRC, $pin)->state, ['failed', 'pending_user', 'pending_fp'], true) && $src->writes === [], 'no fingerprint arrives at all: nothing is written, '.$state(F::SRC, $pin)->last_result);
$f->pass(F::SRC, 3700);
$finish(250);
$ok($state(F::SRC, $pin)->state !== 'done' && $src->writes === [], 'and later neither: '.$state(F::SRC, $pin)->last_result);
// The comparison knows a print here that this server has never received.
$row = $f->db->selectOne('SELECT TOP 1 * FROM adms.fingerprint_inventory_reports');
$index = json_decode(app('encrypter')->decryptString($row->encrypted_index), true);
$put = fn (array $x) => $f->db->update('UPDATE adms.fingerprint_inventory_reports SET encrypted_index=?', [app('encrypter')->encryptString(json_encode($x))]);
$more = $index;
$more['slots']['990054:5'][$f->id[F::SRC]] = 9;
$add('990054');
$put($more);
$finish(80);
$ok($state(F::SRC, '990054')->state === 'failed' && $src->writes === [], 'in the comparison, but not sent: '.$state(F::SRC, '990054')->last_result);
$put($index);
// Nobody has that number, then somebody creates it on the terminal itself, just before the finger is asked for.
$pin = '990055';
$office->user($pin, F::name($pin));
$j = $enroll($pin, 5);
$clear();
$approve($j, $f->id[F::SRC]);
$src->silent = function (string $c) use ($pin, $src) {
    if (str_contains($c, "QUERY FINGERTMP PIN=$pin\t") && ! isset($src->users[$pin])) {
        $src->user($pin, F::name($pin), 14);
    }

    return false;
};
$finish(120);
$src->silent = null;
$ok($state(F::SRC, $pin)->state === 'done' && $src->users[$pin]['pri'] === 14 && $src->writes === [['FINGERTMP', "$pin:5", false]], 'the reply says that the number exists after all: asked again, no user record written, '.$state(F::SRC, $pin)->last_result);

echo "\n[8] Forged answers, refusals, switching off\n";
// Somebody with this serial number gets a question, and the real terminal happens to upload that very finger.
$identity = app(App\Services\TerminalIdentity::class);
$target = App\Models\Device::query()->find($f->id[F::DST]);
$office->user('990029', F::name('990029'));
$j = $enroll('990029', 5);
$approve($j, $f->id[F::DST]);
$impostor->ip = '198.51.100.67';
$hits = 0;
for ($i = 0; $i < 60 && $open(); $i++) {
    $q = $impostor->poll();
    if ($q !== null && preg_match('/PIN=(\d+)\tFID=(\d)/', $q, $m) && isset($dst->prints["$m[1]:$m[2]"])) {
        $dst->upload($m[1], (int) $m[2]);
        $hits++;
    }
    $round(1, false);
}
$ok($hits > 0 && $identity->trusted($target, '203.0.113.20') && ! $identity->trusted($target, '198.51.100.67') && $state(F::DST, '990029')->state === 'done'
    && $impostor->writes === [] && ! array_filter($impostor->wire, fn ($c) => ! str_contains($c, 'QUERY FINGERTMP')), "the real terminal uploads what somebody else was asked for ($hits times): that address stays unknown");
$impostor->ip = '198.51.100.66';
$j = $enroll('990026', 7);
$dst->user('990026', F::name('990026'), 14);
$clear();
$approve($j);
for ($i = 0; $i < 80 && $open(); $i++) {
    $round();
    $s = $state(F::DST, '990026');
    if (preg_match('/^http:(ask|pre)/', (string) $s->last_result, $m)) {
        // Says "nobody here" for the real terminal, from its own address, with the right command number.
        $impostor->reply(App\Services\FingerprintHttpChannel::jobId((int) $s->id, FingerprintHttpDelivery::tag($s->last_result)['attempt'], $m[1]), -10);
    }
}
$ok($state(F::DST, '990026')->state === 'done' && $dst->users['990026']['pri'] === 14 && $dst->writes === [['FINGERTMP', '990026:7', false]], 'a forged "no" from another address changes nothing');
$other->push = 'reject';
$dst->push = 'corrupt';
$j = $enroll('990027', 8);
$approve($j);
$finish(80);
$ok($state(F::OTHER, '990027')->state === 'failed' && $state(F::DST, '990027')->state === 'unknown' && $state(F::SRC, '990027')->state === 'done', 'refused: '.$state(F::OTHER, '990027')->last_result.' · stored differently: '.$state(F::DST, '990027')->last_result);
$other->push = $dst->push = 'ok';
$page('POST', ['action' => 'retry_branches', 'job' => $j->id]);
$finish(80);
$ok($state(F::OTHER, '990027')->state === 'done' && $state(F::DST, '990027')->state === 'conflict', 'retry finishes the first ('.$state(F::OTHER, '990027')->last_result.'); the second keeps what it has: '.$state(F::DST, '990027')->last_result);
$j = $enroll('990028', 9);
$f->db->update("UPDATE adms.device_registry SET state='approved',attendance=1,fingerprints=1,enrollment=1,sync_out=0 WHERE serial=?", [F::OTHER]);
$round();
$ok(str_contains($page()->text, '2 eligible branches'), 'a branch without the permission is not offered');
$clear();
$approve($j);
$round();
$f->boot('off', $on);
$w = count($src->wire) + count($dst->wire);
$round(4);
$ok(count($src->wire) + count($dst->wire) === $w && $src->writes === [] && $dst->writes === [], 'switched off half way: silent');
$ok($src->punch('990101', '2026-12-24 08:00:00')['status'] === 200, 'attendance unaffected');
$f->boot('deliver', $on);
$finish(80);
$ok($state(F::SRC, '990028')->state === 'done' && $state(F::DST, '990028')->state === 'done', 'switched on again: finishes');

$secrets = array_unique(array_merge(...array_map(fn ($t) => array_values($t->prints), array_values($f->t))));
$cache = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($h->dir.'/storage/framework/cache', FilesystemIterator::SKIP_DOTS)) as $file) {
    $cache .= file_get_contents($file->getPathname());
}
$logs = stripslashes(file_get_contents($h->dir.'/storage/logs/laravel.log').file_get_contents($h->dir.'/server.log').$cache
    .json_encode($f->db->select('SELECT payload,parsed_data,error_message FROM adms.raw_logs')).json_encode($f->db->select('SELECT detail FROM adms.device_registry_events')));
$ok(! array_filter($secrets, fn ($s) => str_contains($logs, substr($s, 40, 60))) && ! str_contains($logs, 'SIMSECRET'), 'no templates or terminal passwords in logs, audit or cache');
$ok((int) $f->db->selectOne('SELECT COUNT(*) c FROM dbo.Employee WHERE BadgeNumber LIKE ?', ['9900%'])->c === 99, 'directory unchanged');

echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
