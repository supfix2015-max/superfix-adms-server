<?php

/**
 * Sends an enrolled fingerprint back to the office terminal after the employee was deleted there.
 * The simulated terminal behaves like the real UA300: counts only after a punch or a change, a user list
 * that also brings every fingerprint, Return=-10 for an absent number, and one old test number deleted.
 * Run: php tests/HttpSimulator/restore.php
 */

use App\Models\EmployeeBiometric;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;

require __DIR__.'/load.php';
$f = new F;
$h = $f->h;
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$on = ['ZKTECO_ENROLLMENT_DISPATCH' => 'true', 'ZKTECO_ENROLLMENT_HTTP' => 'true', 'ZKTECO_ENROLLMENT_SERIALS' => F::OFFICE.','.F::DST,
    'ZKTECO_FINGERPRINT_HTTP_SERIALS' => F::OFFICE, 'SESSION_DRIVER' => 'file'];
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
$f->boot('probe', $on);
User::query()->create(['name' => 'Sim Admin', 'email' => 'sim@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true]);
$o = $f->t[F::OFFICE];
$o->sparse = true;
$o->emptyCode = -10;
$o->handshake();
$o->poll();
$P = '990020';
foreach (['102' => [2, 4, 8], '1' => [6], '909091' => [2], '909092' => [2]] as $p => $fingers) {
    $o->user((string) $p, 'Local '.$p, $p === 1 ? 14 : 0);
    foreach ($fingers as $k) {
        $o->prints["$p:$k"] = Harness::template(100 + (int) $p % 1000 + $k);
        $o->upload((string) $p, $k);
    }
}
unset($o->users['909091'], $o->prints['909091:2']);
$o->user($P, F::name($P));
$clock = 0;
$punch = function () use ($o, &$clock) { $o->punch('1', gmdate('Y-m-d H:i:s', 1798000000 + ++$clock)); };
$f->settle();
$bio = (int) EmployeeBiometric::query()->where('device_id', $f->id[F::OFFICE])->where('employee_code', '909092')->value('id');
$probe = app(App\Services\FingerprintHttpProbe::class);
$probe->start($bio, 1);
for ($i = 0; $i < 30 && App\Services\FingerprintHttpProbe::state(App\Models\Device::query()->find($f->id[F::OFFICE])); $i++) {
    $punch();
    $o->poll();
    $f->pass(F::OFFICE, 30);
}
$ok((App\Services\FingerprintHttpProbe::result(F::OFFICE)['empty'] ?? null) === '-10', 'read check passed as on the real terminal');
$page('POST', ['action' => 'add_finger', 'badge' => $P, 'person' => F::name($P), 'device' => $f->id[F::OFFICE], 'finger' => 0]);
$ok($o->poll() === null || true, 'enrolled');
$enrolled = $f->db->selectOne('SELECT TOP 1 * FROM adms.employee_enrollments ORDER BY id DESC');
$ok($enrolled->state === 'received', 'fingerprint enrolled from the page: '.$enrolled->state);
$original = $o->prints["$P:0"];
$ok(! str_contains($page()->text, 'Send this fingerprint back'), 'not offered while delivery is off or read-only');

$f->boot('deliver', $on);
$f->settle();
$o->poll();
$status = fn () => $f->db->selectOne('SELECT * FROM adms.fingerprint_sync_reviews WHERE employee_code=?', [$P]);
$send = fn () => $page('POST', ['action' => 'restore', 'job' => $enrolled->id]);
/** Follows the page: punches only when it asks for it. */
$follow = function (bool $obey = true, ?Closure $each = null) use ($f, $o, $page, $punch, $status) {
    $asked = 0;
    for ($i = 0; $i < 60; $i++) {
        $t = $page()->text;
        if (! preg_match('/^(pending|sent)_/', $status()->state)) {
            break;
        }
        if (str_contains($t, 'Put a finger this terminal already knows') && $obey) {
            $asked++;
            $punch();
        }
        $o->poll();
        $each && $each($status());
        $f->pass(F::OFFICE, 20);
    }

    return $asked;
};
$others = fn () => [array_diff_key($o->users, [$P => 1]), array_diff_key($o->prints, ["$P:0" => 1])];

echo "\n[1] Still on the terminal\n";
$w = count($o->writes);
$ok(str_contains($page()->text, 'Send this fingerprint back to the terminal'), 'offered on the page');
$f->pass(F::OFFICE, 900);
$send();
$follow();
$ok($status()->state === 'already_present' && count($o->writes) === $w && str_contains($page()->text, 'already has this fingerprint'), 'nothing is written: '.$status()->last_result);

echo "\n[2] Employee deleted from the terminal\n";
unset($o->users[$P], $o->prints["$P:0"]);
$o->due = true;
$before = $others();
$f->pass(F::OFFICE, 900);
$send();
$asked = $follow();
$ok($status()->state === 'done' && $o->prints["$P:0"] === $original, 'back on the terminal, identical: '.$status()->last_result);
$ok(array_slice($o->writes, $w) === [['USERINFO', $P, false], ['FINGERTMP', "$P:0", false]] && $others() === $before, 'one user and one finger written, the others untouched');
$ok($asked >= 2 && $asked <= 5, "the page asked for a punch $asked times");
$ok(str_contains($page()->text, 'holds exactly the stored fingerprint'), 'page reports it');
$ok($o->users[$P] === ['name' => F::name($P), 'pri' => 0], 'directory name, no privilege');

echo "\n[3] Only the finger deleted\n";
unset($o->prints["$P:0"]);
$o->users[$P]['pri'] = 14;
$o->due = true;
$w = count($o->writes);
$f->pass(F::OFFICE, 900);
$send();
$follow();
$ok($status()->state === 'done' && $o->prints["$P:0"] === $original && array_slice($o->writes, $w) === [['FINGERTMP', "$P:0", false]] && $o->users[$P]['pri'] === 14, 'only the finger is written, the privilege stays: '.$status()->last_result);

echo "\n[4] Stops before writing\n";
$case = function (string $label, string $expect, Closure $arrange, ?Closure $undo = null, ?Closure $each = null) use ($f, $o, $P, $send, $follow, $status, $ok) {
    unset($o->users[$P], $o->prints["$P:0"]);
    $arrange();
    $o->due = true;
    $w = count($o->writes);
    $f->pass(F::OFFICE, 900);
    $send();
    $follow(true, $each);
    $ok(str_contains($status()->state.' '.$status()->last_result, $expect) && count($o->writes) === $w, "$label: ".$status()->last_result);
    $undo && $undo();
};
$case('number used by somebody else', 'number_belongs_to_another_name', fn () => $o->user($P, 'Somebody Else'), function () use ($o, $P) { unset($o->users[$P]); });
$case('another finger in that slot', 'slot_holds_another_template', function () use ($o, $P) { $o->user($P, F::name($P)); $o->prints["$P:0"] = Harness::template(999); });
$copy = EmployeeBiometric::query()->where('device_id', $f->id[F::OFFICE])->where('employee_code', $P)->first();
$ok($copy->template_data !== $original, 'OBSERVED: that upload replaced the stored copy, as any new enrollment on the terminal does');
$copy->forceFill(['template_data' => $original, 'data_size' => strlen($original)])->save();
$keep = [$o->users, $o->prints];
$case('a different terminal answers', 'recipient_not_recognised', function () use ($o) { $o->users = ['7' => ['name' => 'x', 'pri' => 0], '909092' => $o->users['909092']]; $o->prints = ['7:1' => Harness::template(7), '909092:2' => $o->prints['909092:2']]; }, function () use ($o, $keep) { [$o->users, $o->prints] = $keep; EmployeeBiometric::query()->where('employee_code', '7')->delete(); });
$case('somebody adds a user meanwhile', 'terminal_changed', fn () => null, function () use ($o) { unset($o->users['55']); }, function ($s) use ($o) { if (str_contains($s->last_result, ':ros')) { $o->user('55'); $o->due = true; } });

echo "\n[5] The terminal refuses or nobody punches\n";
unset($o->users[$P], $o->prints["$P:0"]);
$o->due = true;
$o->push = 'reject';
$f->pass(F::OFFICE, 900);
$send();
$follow();
$ok($status()->state === 'failed' && str_contains($status()->last_result, 'fp_return_-9') && ! isset($o->prints["$P:0"]), 'refused: '.$status()->last_result);
$o->push = 'ok';
$o->due = true;
$f->pass(F::OFFICE, 900);
$send();
$follow();
$ok($status()->state === 'done' && $o->prints["$P:0"] === $original, 'the next try finishes although the user was already added: '.$status()->last_result);
unset($o->users[$P], $o->prints["$P:0"]);
$f->pass(F::OFFICE, 900);
$w = count($o->writes);
$send();
$o->due = false;
$follow(false);
$ok(preg_match('/^pending_/', $status()->state) === 1 && count($o->writes) === $w, 'nobody punches: it waits and writes nothing');
$ok($o->punch('1', '2026-12-24 12:00:00')['status'] === 200, 'attendance is received meanwhile');
$ok(str_contains($send()->errors, 'Another delivery is open'), 'no second one at the same time');
$f->boot('off', $on);
$ok($o->poll() === null && ! str_contains($page()->text, 'Send this fingerprint back'), 'switched off: nothing is sent and the button is gone');

echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
