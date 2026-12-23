<?php

/**
 * Random deliveries with random faults, checked against rules that must never break.
 * Run: php tests/HttpSimulator/fuzz.php [runs] [seed]
 */

use App\Models\Device;
use App\Services\FingerprintScan;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;

require __DIR__.'/load.php';
[$runs, $seed] = [(int) ($argv[1] ?? 150), (int) ($argv[2] ?? 20261223)];
mt_srand($seed);
$pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];
$f = new F;
$f->boot('probe');
$dst = $f->dst();
foreach ([801, 802, 803, 804, 805] as $i) {
    $pin = (string) (990000 + $i);
    $dst->user($pin, F::name($i), $i === 801 ? 14 : 0);
    $dst->prints["$pin:0"] = Harness::template($i);
    $dst->upload($pin, 0);
}
$f->settle();
if (! $f->probe(F::DST)) {
    exit("read check did not pass\n");
}
$f->boot('deliver');
$f->t[F::SRC]->poll();
[$users, $prints] = [$dst->users, $dst->prints];
$faults = ['lose_command', 'lose_ack', 'lose_upload', 'lose_one_upload', 'lose_both', 'ack_first', 'duplicate', 'late_upload', 'late_ack', 'late_both'];
$broken = [];
$tally = [];
for ($r = 1; $r <= $runs; $r++) {
    $pin = (string) (990000 + $r);
    $fid = mt_rand(0, 9);
    [$dst->users, $dst->prints, $dst->writes, $dst->held, $dst->faults] = [$users, $prints, [], [], []];
    [$dst->push, $dst->batch, $dst->hiddenUsers, $dst->after] = [$pick(['ok', 'ok', 'ok', 'ok', 'ack_only', 'corrupt', 'reject']), mt_rand(1, 6), mt_rand(0, 9) ? 0 : 1, null];
    $f->pass(F::DST, 90000);
    $f->db->update("UPDATE adms.employee_biometrics SET device_id=0 WHERE device_id=? AND employee_code<'990801'", [$f->id[F::DST]]);
    $n = $f->approve($pin, $fid, (bool) mt_rand(0, 3));
    $want = $f->t[F::SRC]->prints["$pin:$fid"];
    // What is really on the terminal; the server is not told.
    if ($known = mt_rand(0, 2) === 0) {
        $dst->user($pin, $pick([F::name($r), F::name($r), 'Someone Else']), $pick([0, 14]));
        if (mt_rand(0, 1)) {
            $dst->prints["$pin:$fid"] = $pick([$want, Harness::template(5000 + $r)]);
        }
    }
    [$u0, $p0] = [$dst->users, $dst->prints];
    if ($known && mt_rand(0, 1)) {
        app(FingerprintScan::class)->start(Device::query()->find($f->id[F::DST]), 1, true);
    }
    $rate = $pick([0, 0, 8, 25, 50]);
    $dst->faults = array_map(fn () => mt_rand(1, 100) <= $rate ? $pick($faults) : '', range(1, 14));
    $local = null;
    if (! mt_rand(0, 7)) {
        $at = mt_rand(1, 4);
        $dst->after = function (string $cmd, $t) use (&$at, &$local, $pin, $fid, $r) {
            if (--$at === 0) {
                if (! isset($t->users[$pin])) {
                    $t->user($pin, 'Typed On Device', 14);
                    $t->prints["$pin:$fid"] ??= Harness::template(9000 + $r);
                    $local = [$t->users[$pin], $t->prints["$pin:$fid"]];
                }
                $t->after = null;
            }
        };
    }
    for ($i = 0; $i < 60; $i++) {
        $dst->poll();
        if ($dst->held && ! mt_rand(0, 3)) {
            $dst->flush();
        }
        $f->pass(F::DST, mt_rand(5, 60));
        $j = $f->job($n);
        if (! preg_match('/^(pending|sent)_/', $j->state)) {
            if (in_array($j->state, ['failed', 'unknown'], true) && ! mt_rand(0, 1) && explode(':', $j->last_result)[2] < 3) {
                $f->http()->retry($n, 1);
                continue;
            }
            break;
        }
    }
    $dst->flush();
    $j = $f->job($n);
    $key = $j->state.(in_array($j->state, ["done", "already_present"], true) ? "" : " ".preg_replace("/_\d+_of_\d+|-?\d+$/", "", $f->note($j)));
    $tally[$key] = ($tally[$key] ?? 0) + 1;
    $attempts = (int) explode(':', $j->last_result)[2];
    foreach ($u0 as $p => $before) {
        if ($dst->users[$p] !== $before) {
            $broken[] = "run $r: existing user changed: {$j->last_result}";
        }
    }
    foreach ($p0 as $slot => $before) {
        if ($dst->prints[$slot] !== $before) {
            $broken[] = "run $r: occupied slot overwritten: {$j->last_result}";
        }
    }
    if ($local && [$dst->users[$pin], $dst->prints["$pin:$fid"]] !== $local) {
        $broken[] = "run $r: local registration overwritten: {$j->last_result}";
    }
    if (in_array($j->state, ['done', 'already_present'], true) && ($dst->prints["$pin:$fid"] ?? null) !== $want) {
        $broken[] = "run $r: {$j->state} but the terminal holds something else";
    }
    if (count(array_filter($dst->writes, fn ($w) => $w[0] === 'FINGERTMP')) > $attempts) {
        $broken[] = "run $r: more than one template command per attempt";
    }
    if ($dst->hiddenUsers && array_filter($dst->writes, fn ($w) => $w[0] === 'USERINFO')) {
        $broken[] = "run $r: user written although the list was incomplete";
    }
    if (preg_match('/^(pending|sent)_/', $j->state)) {
        $f->db->update("UPDATE adms.fingerprint_sync_reviews SET state='rejected' WHERE id=?", [$n]);
    }
}
ksort($tally);
echo "$runs runs, seed $seed: ".json_encode(array_filter($tally))."\n".count($broken)." broken rules\n".implode("\n", array_slice($broken, 0, 15))."\n";
exit($broken ? 1 : 0);
