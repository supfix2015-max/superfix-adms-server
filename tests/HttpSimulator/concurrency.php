<?php

/**
 * What only a real SQL Server can show: simultaneous requests, row locks, deadlocks,
 * rolled back and half-finished transactions, and lost database connections.
 * Synthetic data, disposable database on this machine. See SqlServer.php for the settings.
 *
 * Run: php tests/HttpSimulator/concurrency.php [seconds of load]
 */

use App\Models\Device;
use App\Models\EmployeeBiometric;
use App\Services\FingerprintHttpChannel;
use App\Services\OfficeFingerprintInbox;
use Illuminate\Support\Facades\Cache;
use Tests\HttpSimulator\Fixture as F;
use Tests\HttpSimulator\Harness;
use Tests\HttpSimulator\SimTerminal;
use Tests\HttpSimulator\SqlServer;

require __DIR__.'/load.php';
if (! SqlServer::on()) {
    exit("Set ADMS_SIM_SQLSRV first.\n");
}
putenv('ADMS_SIM_WORKERS=10');
$f = new F;
[$h, $db] = [$f->h, $f->db];
$ok = fn (bool $v, string $l) => $h->check($v, $l);
$one = fn (string $sql, array $b = []) => ((array) $db->selectOne($sql, $b))['n'];
$extra = ['LEGACY_SQLSRV_ATTENDANCE_WRITE_ENABLED' => 'true', 'LEGACY_SQLSRV_ATTENDANCE_WRITE_SERIALS' => F::SRC, 'LEGACY_SQLSRV_ATTENDANCE_TIMEZONE' => 'Asia/Dubai'];

// ---- Tools -------------------------------------------------------------------

$begin = function (array $requests) use ($f): array {
    $multi = curl_multi_init();
    $hs = [];
    foreach ($requests as $k => [$method, $uri, $body, $ip]) {
        $c = curl_init('http://127.0.0.1:'.$f->h->port.$uri);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_FRESH_CONNECT => true, CURLOPT_TIMEOUT => 40,
            CURLOPT_HTTPHEADER => ['Host: at1.superfix.ae', "X-Forwarded-For: $ip", 'X-Forwarded-Proto: http', 'Content-Type: text/plain', 'Expect:']]
            + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
        curl_multi_add_handle($multi, $hs[$k] = $c);
    }
    $until = microtime(true) + 0.05;
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.01);
    } while ($running && microtime(true) < $until);

    return [$multi, $hs];
};
$finish = function (array $flight): array {
    [$multi, $hs] = $flight;
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.05);
    } while ($running);

    return array_map(fn ($c) => ['status' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => (string) curl_multi_getcontent($c), 'time' => curl_getinfo($c, CURLINFO_TOTAL_TIME)], $hs);
};
$fire = fn (array $requests) => $finish($begin($requests));
$commands = fn (array $answers) => array_values(array_filter(array_column($answers, 'body'), fn ($b) => str_starts_with($b, 'C:')));
$workers = function (array $calls, float $delay = 1.2) use ($h): array {
    $start = sprintf('%.4f', microtime(true) + $delay);
    $run = [];
    foreach ($calls as $k => $call) {
        $run[$k] = proc_open([PHP_BINARY, __DIR__.'/worker.php', $start, json_encode($call)], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $h->dir.'/server.log', 'a']],
            $pipes[$k], null, ['ADMS_SIM_DIR' => $h->dir, 'PATH' => getenv('PATH')]);
    }

    return [$run, $pipes ?? []];
};
$join = function (array $group): array {
    [$run, $pipes] = $group;
    $out = [];
    foreach ($run as $k => $p) {
        $out[$k] = json_decode((string) stream_get_contents($pipes[$k][1]), true) ?? ['ok' => false, 'error' => 'no output'];
        proc_close($p);
    }

    return $out;
};
$phase = fn (int $n) => explode(':', (string) $f->job($n)->last_result)[1] ?? '';
/** Heartbeats until the next one would be answered with the command that opens $stage. */
$until = function (int $n, string $stage) use ($f, $phase): void {
    $before = ['ros' => 'new', 'pre' => 'proved', 'usr' => 'clear', 'fp' => 'made', 'rb' => 'verify'][$stage];
    for ($i = 0; $i < 30; $i++) {
        if ($before === 'new') {
            return;
        }
        if ($stage === 'usr' && $phase($n) === 'pre+') {
            $f->pass(F::DST, 60);

            return;
        }
        if ($stage === 'pre' && str_starts_with($phase($n), 'ros')) {
            $f->pass(F::DST, 30);

            return;
        }
        if ($phase($n) === $before) {
            return;
        }
        $f->dst()->poll();
        if ($phase($n) !== $before && ! ($stage === 'usr' && $phase($n) === 'pre+') && ! ($stage === 'pre' && str_starts_with($phase($n), 'ros'))) {
            $f->pass(F::DST, 30);
        }
    }
    throw new RuntimeException("Job $n did not reach $stage: ".$f->job($n)->last_result);
};
$deadlocks = fn () => (int) $one("SELECT cntr_value n FROM sys.dm_os_performance_counters WHERE counter_name LIKE 'Number of Deadlocks/sec%' AND instance_name='_Total'");
/** The application session that waits for a lock held by $holder. */
$blocked = function (int $holder, float $max = 10) use ($db): ?int {
    for ($t = microtime(true); microtime(true) - $t < $max; usleep(20000)) {
        if ($r = $db->selectOne('SELECT TOP 1 session_id n FROM sys.dm_exec_requests WHERE blocking_session_id=?', [$holder])) {
            return (int) $r->n;
        }
    }

    return null;
};
$holder = function (string $sql, array $bind = []) use (&$spid): PDO {
    $p = SqlServer::pdo();
    $spid = (int) $p->query('SELECT @@SPID n')->fetch()->n;
    $p->beginTransaction();
    $s = $p->prepare($sql);
    $s->execute($bind);
    $s->closeCursor();

    return $p;
};
$dst = null;
$pin = 990100;
$job = function (bool $user = true, int $fid = 3) use (&$pin, $f): int {
    $f->pass(F::DST, 900);
    $f->db->update("UPDATE adms.fingerprint_sync_reviews SET state='rejected' WHERE target_device_id=? AND (state LIKE 'pending%' OR state LIKE 'sent%')", [$f->id[F::DST]]);
    $f->dst()->faults = [];
    $f->dst()->push = 'ok';

    return $f->approve((string) ++$pin, $fid, $user);
};
$pushed = fn (int $n) => count(array_filter($f->dst()->writes, fn ($w) => $w[0] === 'FINGERTMP' && str_starts_with($w[1], $f->job($n)->employee_code.':')));
$right = fn (int $n) => ($f->dst()->prints[$f->job($n)->employee_code.':3'] ?? null) === $f->t[F::SRC]->prints[$f->job($n)->employee_code.':3'];

// ---- Server, schema and permissions --------------------------------------------

echo $one("SELECT CONCAT(CONVERT(varchar(40),SERVERPROPERTY('ProductVersion')),' ',CONVERT(varchar(60),SERVERPROPERTY('Edition')),', read committed snapshot ',(SELECT is_read_committed_snapshot_on FROM sys.databases WHERE name=DB_NAME())) n")
    .', pdo_sqlsrv '.phpversion('pdo_sqlsrv')."\n\nA. Schema and permissions\n";
$app = SqlServer::restricted();
$denied = function (string $sql) use ($app): bool {
    try {
        $app->exec($sql);

        return false;
    } catch (PDOException $e) {
        return (bool) preg_match('/permission (was )?denied|permission/i', $e->getMessage());
    }
};
$ok($app->query('SELECT SUSER_SNAME() n')->fetch()->n === 'adms_v2_app', 'the application signs in as adms_v2_app');
foreach (["INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES('1','x')", 'UPDATE dbo.Employee SET NAME=NULL', 'DELETE FROM dbo.Attendance', 'CREATE TABLE adms.x(i int)', 'DROP TABLE adms.fingerprint_sync_reviews'] as $sql) {
    $ok($denied($sql), 'denied: '.$sql);
}
$f->boot('probe', $extra);
$dst = $f->dst();
foreach ($f->t as $t) {
    $t->handshake();
    $t->poll();
}
foreach ([61, 62, 63, 64] as $i) {
    $p = (string) (990000 + $i);
    $dst->user($p, F::name($i), $i === 61 ? 14 : 0);
    $dst->prints["$p:0"] = Harness::template($i);
    $dst->upload($p, 0);
}
$f->settle();
$ok($f->probe(F::DST) !== null, 'read check passes');
$f->boot('deliver', $extra);
[$users, $dead] = [$dst->users, $deadlocks()];

// ---- Concurrency ---------------------------------------------------------------

echo "\nB. Simultaneous requests\n";
$ids = [];
$most = $double = $twice = $errors = 0;
$bad = [];
for ($r = 0; $r < 12; $r++) {
    $n = $job();
    for ($i = 0; $i < 25 && preg_match('/^(pending|sent)_/', $f->job($n)->state); $i++) {
        $a = $fire(array_fill(0, 6, $dst->pollRequest()));
        $errors += count(array_filter($a, fn ($x) => $x['status'] !== 200));
        $c = $commands($a);
        $most = max($most, count($c));
        if ($c) {
            preg_match('/^C:(\d+):(.+)$/s', rtrim($c[0], "\r\n"), $m);
            $double += isset($ids[$m[1]]) ? 1 : 0;
            $ids[$m[1]] = true;
            $dst->wire[] = rtrim($c[0]);
            [$code, $up] = $dst->execute($m[2]);
            // Uploads, repeated acknowledgements and further heartbeats all at the same moment.
            $a = $fire([...array_map(fn ($u) => $dst->uploadRequest($u[1]), $up), ...array_fill(0, 3, $dst->ackRequest($m[1], $code)), ...array_fill(0, 2, $dst->pollRequest())]);
            $errors += count(array_filter($a, fn ($x) => $x['status'] !== 200));
            foreach ($commands($a) as $next) {
                // A heartbeat that overtook the acknowledgement may already carry the next step.
                preg_match('/^C:(\d+):(.+)$/s', rtrim($next, "\r\n"), $m);
                $double += isset($ids[$m[1]]) ? 1 : 0;
                $ids[$m[1]] = true;
                $dst->receive($next);
            }
        }
        $f->pass(F::DST, 30);
    }
    $j = $f->job($n);
    $twice += $pushed($n) > 1 ? 1 : 0;
    if ($j->state !== 'done' || ! $right($n)) {
        $bad[] = $j->last_result;
    }
}
$ok($most === 1, "12 deliveries, every heartbeat sent 6 times at once: never more than $most command per round");
$ok($double === 0 && $twice === 0, 'no command number issued twice, no template sent twice ('.count($ids).' commands)');
$ok($bad === [], 'all 12 finished as done and verified'.($bad ? ': '.implode(', ', $bad) : ''));
$ok($errors === 0, "no request failed ($errors errors)");
$ok($one("SELECT COUNT(*) n FROM (SELECT LEFT(CONVERT(varchar(200),detail),CHARINDEX(' ',detail+' ',5)) j FROM adms.device_registry_events WHERE event_name='fp_http_done' GROUP BY LEFT(CONVERT(varchar(200),detail),CHARINDEX(' ',detail+' ',5)) HAVING COUNT(*)>1) x") === '0', 'one audit entry per completed delivery');

$src = $f->t[F::SRC];
$fresh = function () use (&$pin, $f, $src): object {
    $p = (string) ++$pin;
    $src->user($p, F::name($p));
    $src->prints["$p:3"] = Harness::template(3000 + $pin);
    $src->upload($p, 3);

    return EmployeeBiometric::query()->where('device_id', $f->id[F::SRC])->where('employee_code', $p)->firstOrFail();
};
[$rows, $added, $err] = [[], 0, []];
for ($r = 0; $r < 5; $r++) {
    $b = $fresh();
    $call = ['do' => 'approve', 'id' => $b->id, 'hash' => strtoupper(hash('sha256', $b->template_data)), 'targets' => [$f->id[F::DST]], 'user' => true];
    $out = $join($workers(array_map(fn ($a) => $call + ['actor' => $a], [1, 2, 3, 4])));
    $added += array_sum(array_column($out, 'result'));
    $err = [...$err, ...array_filter(array_column($out, 'error'))];
    $rows[] = $one('SELECT COUNT(*) n FROM adms.fingerprint_sync_reviews WHERE source_biometric_id=?', [$b->id]);
}
$ok($rows === array_fill(0, 5, '1') && $added === 5 && ! $err, '4 operators approve the same finger at once, 5 times: always one job'.($err ? ' ERR '.$err[0] : ''));
$mixed = [];
for ($r = 0; $r < 5; $r++) {
    $b = $fresh();
    $call = ['id' => $b->id, 'hash' => strtoupper(hash('sha256', $b->template_data)), 'targets' => [$f->id[F::DST]], 'user' => true];
    $join($workers([['do' => 'approve', 'actor' => 1] + $call, ['do' => 'reject', 'actor' => 2] + $call]));
    $mixed[] = $one('SELECT COUNT(DISTINCT CASE WHEN state=\'rejected\' THEN 1 ELSE 0 END) n FROM adms.fingerprint_sync_reviews WHERE source_biometric_id=?', [$b->id]);
}
$ok($mixed === array_fill(0, 5, '1'), 'approve and reject at once: only one of the two decisions is recorded');
$n = $job();
$dst->faults = ['lose_command'];
$f->drive(F::DST, $n);
$out = $join($workers(array_map(fn ($a) => ['do' => 'retry', 'id' => $n, 'actor' => $a], [1, 2, 3, 4])));
$ok(count(array_filter($out, fn ($o) => $o['ok'])) === 1 && explode(':', $f->job($n)->last_result)[2] === '2', '4 operators retry at once: the attempt rises by one, three are refused');

echo "\nC. Duplicate and late replies\n";
$late = $race = [];
for ($r = 0; $r < 6; $r++) {
    // The reply to attempt 1 arrives at the very moment an operator starts attempt 2.
    $n = $job();
    $until($n, 'fp');
    $dst->faults = ['late_ack'];
    $dst->poll();
    $f->pass(F::DST, 400);
    $dst->poll();
    $ack = $dst->ackRequest(FingerprintHttpChannel::jobId($n, 1, 'fp'));
    $w = $workers([['do' => 'retry', 'id' => $n, 'actor' => 1]], 0.6);
    usleep(550000 + 20000 * $r);
    $fire(array_fill(0, 4, $ack));
    $join($w);
    $fire(array_fill(0, 2, $ack));
    $late[] = $f->job($n)->state.' '.$f->job($n)->last_result;
    $dst->held = [];
}
$ok(array_unique($late) === ['pending_user http:again:2:u:n'], 'late reply to attempt 1 racing with the retry: '.implode(' | ', array_unique($late)));
// The same question is open again in attempt 2 when the reply to attempt 1 finally arrives.
$n = $job();
$until($n, 'pre');
$dst->faults = ['late_ack'];
$dst->poll();
$f->pass(F::DST, 400);
$dst->poll();
$dst->held = [];
$f->http()->retry($n, 1);
$f->pass(F::DST, 900);
$dst->poll();
$until($n, 'pre');
$dst->faults = ['late_ack'];
$dst->poll();
$fire(array_fill(0, 4, $dst->ackRequest(FingerprintHttpChannel::jobId($n, 1, 'pre'))));
$held = $f->job($n)->last_result;
$dst->flush();
$ok($held === 'http:pre:2:u:n' && $f->job($n)->last_result === 'http:pre+:2:u:n' && $f->drive(F::DST, $n)->state === 'done' && $pushed($n) === 1,
    "late reply to attempt 1 while attempt 2 waits for the same answer: ignored ($held), only its own reply counts");
for ($r = 0; $r < 10; $r++) {
    // The deadline and the reply hit the same row at once: one wins, the job is never in between.
    $n = $job();
    $until($n, 'fp');
    $dst->faults = ['late_ack'];
    $dst->poll();
    $f->pass(F::DST, 301);
    $a = $fire([$dst->pollRequest(), $dst->ackRequest(FingerprintHttpChannel::jobId($n, 1, 'fp')), $dst->pollRequest()]);
    $j = $f->job($n);
    $key = explode(':', $j->last_result)[1];
    $race[$key] = ($race[$key] ?? 0) + 1;
    if (array_filter($commands($a), fn ($c) => str_contains($c, 'UPDATE')) || $pushed($n) !== 1) {
        $race['BROKEN'] = 1;
    }
    $dst->held = [];
}
ksort($race);
$ok(! array_diff(array_keys($race), ['timeout', 'verify', 'rb']), 'deadline against reply, 10 times, template never repeated: '.json_encode($race));

// ---- Locks and deadlocks ---------------------------------------------------------

echo "\nD. Locks and deadlocks\n";
$ok($deadlocks() === $dead, 'no deadlock in all of the above');
$n = $job();
$until($n, 'fp');
$lock = $holder('UPDATE adms.fingerprint_sync_reviews SET updated_at=updated_at WHERE id=?', [$n]);
$flight = $begin([$dst->pollRequest(), $dst->pollRequest()]);
$wait = $blocked($spid);
$t0 = microtime(true);
$other = $f->t[F::OTHER]->punch('990062', '2026-12-23 08:00:00');
$ms = (int) ((microtime(true) - $t0) * 1000);
$ok($wait !== null && $other['status'] === 200, "a delivery waiting for a locked job does not hold up another terminal's punch ({$ms} ms)");
$lock->rollBack();
$a = $finish($flight);
$c = $commands($a);
$ok(count($c) === 1 && str_contains($c[0], 'UPDATE FINGERTMP'), 'after the lock is released exactly one heartbeat gets the template');
$dst->receive($c[0]);
$ok($f->drive(F::DST, $n)->state === 'done' && $pushed($n) === 1, 'and the delivery completes');
// Someone keeps the job locked. The waiting delivery holds the terminal's own row, which every punch needs.
$n = $job();
$until($n, 'fp');
$lock = $holder('UPDATE adms.fingerprint_sync_reviews SET updated_at=updated_at WHERE id=?', [$n]);
$flight = $begin([$dst->pollRequest()]);
$wait = $blocked($spid);
$punch = $fire([$dst->uploadRequest("990061\t2026-12-23 08:30:00\t0\t1\t0\t0\t0\n", 'ATTLOG') ])[0];
$released = $db->selectOne('SELECT COUNT(*) n FROM sys.dm_exec_requests WHERE blocking_session_id=?', [$spid])->n;
$lock->rollBack();
$a = $finish($flight);
$ok($wait !== null && $punch['status'] === 200 && $punch['time'] < 10 && $released === '0' && ! $commands($a),
    sprintf('job locked by someone else and never released: the delivery gives up, the same terminal can punch after %.1f s (HTTP %d)', $punch['time'], $punch['status']));
$ok($f->drive(F::DST, $n)->state === 'done' && $pushed($n) === 1, 'and the delivery completes later');
foreach (['pre', 'usr', 'fp', 'rb'] as $stage) {
    $n = $job();
    $until($n, $stage);
    [$d0, $x0] = [$deadlocks(), $pushed($n)];
    // The application locks terminal then job. This session holds the job and then asks for the terminal.
    $lock = $holder('SET DEADLOCK_PRIORITY HIGH; UPDATE adms.fingerprint_sync_reviews SET updated_at=updated_at WHERE id=?', [$n]);
    $flight = $begin([$dst->pollRequest()]);
    $wait = $blocked($spid);
    $lock->query('SELECT id FROM adms.devices WITH (UPDLOCK, ROWLOCK) WHERE id='.$f->id[F::DST])->fetchAll();
    $lock->commit();
    $a = $finish($flight);
    $c = $commands($a);
    $hit = $deadlocks() - $d0;
    $state = $f->job($n)->last_result;
    if ($c) {
        $dst->receive($c[0]);
    }
    $j = $f->drive(F::DST, $n);
    // SQL Server looks for deadlocks every few seconds. If the 3 s lock limit ends first, the delivery gives up by itself.
    $how = $hit === 1 ? 'chosen as victim' : 'gave up at the lock limit';
    $ok($wait !== null && ($hit === 1 || $hit === 0 && ! $c) && $a[0]['status'] === 200 && count($c) <= 1 && $j->state === 'done' && $pushed($n) === 1 && $right($n),
        "forced deadlock before '$stage': application $how, rolled back, ".($c ? 'repeated in the same heartbeat' : 'nothing sent').", one template, {$j->state}");
}
// Same collision while the roster read starts: the file cache is not part of the transaction.
$n = $job();
$db->update("UPDATE adms.fingerprint_sync_reviews SET last_result='http:new:1:u:n' WHERE id=?", [$n]);
$lock = $holder('SET DEADLOCK_PRIORITY HIGH; UPDATE adms.fingerprint_sync_reviews SET updated_at=updated_at WHERE id=?', [$n]);
$flight = $begin([$dst->pollRequest()]);
$wait = $blocked($spid);
$lock->query('SELECT id FROM adms.devices WITH (UPDLOCK, ROWLOCK) WHERE id='.$f->id[F::DST])->fetchAll();
$lock->commit();
$a = $finish($flight);
if ($c = $commands($a)) {
    $dst->receive($c[0]);
}
$ok($f->drive(F::DST, $n)->state === 'done' && $pushed($n) === 1, 'forced deadlock at the start of the user list: finishes normally');

// ---- Transactions and lost connections ---------------------------------------------

echo "\nE. Lost connections and unfinished transactions\n";
foreach (['usr', 'fp'] as $stage) {
    $n = $job();
    $until($n, $stage);
    $was = [$f->job($n)->state, $f->job($n)->last_result];
    $lock = $holder('UPDATE adms.fingerprint_sync_reviews SET updated_at=updated_at WHERE id=?', [$n]);
    $flight = $begin([$dst->pollRequest()]);
    $wait = $blocked($spid);
    $db->statement('KILL '.(int) $wait);
    $a = $finish($flight);
    $lock->rollBack();
    $j = $f->job($n);
    $ok($wait !== null && ! $commands($a) && [$j->state, $j->last_result] === $was, "session killed inside the transaction before '$stage': nothing sent, job unchanged ({$j->state} {$j->last_result}, HTTP {$a[0]['status']})");
    $j = $f->drive(F::DST, $n);
    $ok($j->state === 'done' && $pushed($n) === 1, 'the next heartbeat continues: '.$j->last_result);
}
$listen = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($listen, false), ':'), 1);
fclose($listen);
$proxy = proc_open([PHP_BINARY, __DIR__.'/fault-proxy.php', (string) $port, SqlServer::address()[1], $h->dir], [['file', '/dev/null', 'r'], ['file', $h->dir.'/server.log', 'a'], ['file', $h->dir.'/server.log', 'a']], $_);
register_shutdown_function(function () use (&$proxy) {
    if ($proxy) {
        proc_terminate($proxy);
    }
});
usleep(300000);
putenv("ADMS_SIM_SQLSRV_APP_PORT=$port");
$f->boot('deliver', $extra);
$cut = function (array $rule) use ($h): void {
    @unlink($h->dir.'/fault.log');
    file_put_contents($h->dir.'/fault.json', json_encode($rule));
    usleep(120000);
};
$cuts = fn () => is_file($h->dir.'/fault.log') ? count(file($h->dir.'/fault.log')) : 0;
$mark = 'fingerprint_sync_reviews] set';
foreach (['pre', 'usr', 'fp', 'rb'] as $stage) {
    foreach (['before', 'after'] as $when) {
        $n = $job();
        $until($n, $stage);
        $cut(['needle' => $mark, 'at' => 'commit', 'when' => $when, 'times' => 1]);
        $a = $fire([$dst->pollRequest()]);
        $hit = $cuts();
        $cut([]);
        $j = $f->drive(F::DST, $n);
        // Lost before the commit: everything is undone and repeated. Lost after it: the command counts as
        // sent although the terminal never got it, so the job stops as unknown instead of guessing.
        $want = $when === 'before' ? 'done' : 'unknown';
        $ok($hit === 1 && ! $commands($a) && $j->state === $want && $pushed($n) === ($when === 'before' || $stage === 'rb' ? 1 : 0),
            "connection cut $when the commit that sends '$stage': {$j->state} ".$f->note($j).", templates sent {$pushed($n)}");
        if ($when === 'after') {
            $f->http()->retry($n, 1);
            $f->pass(F::DST, 900);
            $k = $f->drive(F::DST, $n);
            $done = $k->state === 'done' && $right($n) || $k->state === 'failed' && $f->note($k) === 'slot_not_proven_empty_run_full_read' || $k->state === 'already_present' && $right($n);
            $ok($done && $pushed($n) <= 1, "   retry by an operator: {$k->state} ".$f->note($k).", templates sent in total {$pushed($n)}");
        }
    }
}
foreach (['before', 'after'] as $when) {
    $n = $job();
    $until($n, 'fp');
    $dst->faults = ['late_ack'];
    $dst->poll();
    $cut(['needle' => $mark, 'at' => 'commit', 'when' => $when, 'times' => 1]);
    $r = $dst->reply(FingerprintHttpChannel::jobId($n, 1, 'fp'), 0);
    $hit = $cuts();
    $cut([]);
    $first = $phase($n);
    $dst->flush();
    $j = $f->drive(F::DST, $n);
    $ok($hit === 1 && $r['status'] === 500 && $first === ($when === 'before' ? 'fp' : 'verify') && $j->state === 'done' && $pushed($n) === 1,
        "connection cut $when the commit of a reply: terminal is told to repeat it (HTTP {$r['status']}), then {$j->state} once");
}
$n = $job();
$until($n, 'fp');
$dst->push = 'reject';
$dst->faults = ['late_ack'];
$dst->poll();
$cut(['needle' => 'device_registry_events', 'at' => 'statement', 'times' => 1]);
$r = $dst->reply(FingerprintHttpChannel::jobId($n, 1, 'fp'), -9);
$cut([]);
$first = $f->job($n)->state;
$dst->flush();
$ok($first === 'sent_fp' && $f->job($n)->state === 'failed' && $one("SELECT COUNT(*) n FROM adms.device_registry_events WHERE event_name='fp_http_failed' AND detail LIKE ?", ["job $n %"]) === '1',
    'cut between the result and its audit entry: both are undone, then both are written once');

echo "\nF. Attendance during the same faults\n";
$count = fn (string $p, string $at) => [$one('SELECT COUNT(*) n FROM adms.attendance_logs WHERE employee_code=? AND raw_payload LIKE ?', [$p, "%$at%"]), $one('SELECT COUNT(*) n FROM dbo.Attendance WHERE BadgeNumber=? AND VerifyTime=?', [$p, str_replace(' ', 'T', $at)])];
foreach ([['attendance_logs]', 'before', 'adms'], ['attendance_logs]', 'after', 'adms'], ['[Attendance]', 'before', 'dbo'], ['[Attendance]', 'after', 'dbo']] as $i => [$needle, $when, $where]) {
    $at = '2026-12-23 09:0'.$i.':00';
    $cut(['needle' => 'insert into '.($where === 'adms' ? '[attendance_logs]' : '[dbo].[Attendance]'), 'at' => 'commit', 'when' => $when, 'times' => 1]);
    $a = $src->punch('990062', $at)['status'];
    $hit = $cuts();
    $cut([]);
    if ($where === 'dbo') {
        // PHP ends the process that lost this connection, after answering. PHP-FPM replaces it; the
        // built-in test server cannot, and stops completely when it was the parent process.
        $f->boot('deliver', $extra);
    }
    $b = $src->punch('990062', $at)['status'];
    $ok($hit === 1 && $a === 500 && $b === 200 && $count('990062', $at) === ['1', '1'], "cut $when the commit in $where: not confirmed (HTTP $a), repeated by the terminal, stored once in adms and dbo ".json_encode($count('990062', $at)));
}
$status = [];
for ($i = 0; $i < 8; $i++) {
    $at = sprintf('2026-12-23 10:%02d:00', $i);
    $a = $fire(array_fill(0, 5, $src->uploadRequest("990063\t$at\t0\t1\t0\t0\t0\n", 'ATTLOG')));
    foreach ($a as $x) {
        $status[$x['status']] = ($status[$x['status']] ?? 0) + 1;
    }
    $f->pass(F::SRC, 60);
    $status['resend '.$src->punch('990063', $at)['status']] = 1;
    if ($count('990063', $at) !== ['1', '1']) {
        $status['BROKEN'] = json_encode($count('990063', $at));
    }
}
$ok(! isset($status['BROKEN']) && ! isset($status['resend 500']), 'the same punch sent 5 times at once, 8 times over: stored once in adms and dbo '.json_encode($status));
$cut(['down' => true]);
$at = '2026-12-23 11:00:00';
$a = [$src->punch('990064', $at)['status'], $dst->http('GET', $dst->pollRequest()[1])];
$ok($a[0] !== 200 && ! str_starts_with($a[1]['body'], 'C:'), "database unreachable: punch not confirmed (HTTP {$a[0]}), heartbeat gets no command (HTTP {$a[1]['status']})");
$n0 = $one("SELECT COUNT(*) n FROM adms.attendance_logs WHERE employee_code='990064'");
$cut([]);
$ok($src->punch('990064', $at)['status'] === 200 && $count('990064', $at) === ['1', '1'] && $n0 === '0', 'after recovery the repeated punch is stored once');
if ($box = getenv('ADMS_SIM_SQLSRV_CONTAINER')) {
    $n = $job();
    $until($n, 'fp');
    exec('docker restart -t 0 '.escapeshellarg($box).' 2>&1', $_, $code);
    $seen = [];
    for ($t = microtime(true); microtime(true) - $t < 120; usleep(500000)) {
        $s = $src->punch('990064', '2026-12-23 12:00:00')['status'];
        $seen[$s] = ($seen[$s] ?? 0) + 1;
        if ($s === 200) {
            break;
        }
    }
    $db->reconnect();
    $j = $f->drive(F::DST, $n);
    $ok($code === 0 && isset($seen[200]) && $count('990064', '2026-12-23 12:00:00') === ['1', '1'], 'server killed and restarted: punch refused until the database is back, then stored once '.json_encode($seen));
    $ok(in_array($j->state, ['done', 'failed'], true) && $pushed($n) <= 1 && ($j->state !== 'done' || $right($n)), "delivery open during the restart: {$j->state} ".$f->note($j).", templates sent {$pushed($n)}");
} else {
    echo "  SKIP  server restart (set ADMS_SIM_SQLSRV_CONTAINER)\n";
}
proc_terminate($proxy);
$proxy = null;
putenv('ADMS_SIM_SQLSRV_APP_PORT');

// ---- Office loop, steady load in real time --------------------------------------------

echo "\nG. Office terminal and steady load\n";
$f->boot('deliver', $extra);
$office = $f->t[F::OFFICE];
foreach (['909092', '700001', '700002'] as $i => $p) {
    $office->user($p, $i ? 'Office '.$i : 'TEST');
    $office->prints["$p:2"] = Harness::template(900 + $i);
    $office->upload($p, 2);
}
$f->settle();
$bio = EmployeeBiometric::query()->where('device_id', $f->id[F::OFFICE])->where('employee_code', '909092')->firstOrFail();
$hash = strtoupper(hash('sha256', $bio->template_data));
app(OfficeFingerprintInbox::class)->review((int) $bio->id, OfficeFingerprintInbox::reference((object) ['device_id' => $bio->device_id, 'id' => $bio->id, 'employee_code' => $bio->employee_code,
    'template_index' => $bio->template_index, 'is_valid' => (int) $bio->is_valid, 'version_hash' => $hash]), 'source', 1);
$ok($f->probe(F::OFFICE, (int) $bio->id) !== null, 'office read check');
$out = $join($workers(array_map(fn ($p) => ['do' => 'office', 'id' => (int) $bio->id, 'pin' => $p, 'actor' => 1], ['909093', '909094', '909093'])));
$ok(count(array_filter($out, fn ($o) => $o['ok'])) === 1 && $one("SELECT COUNT(*) n FROM adms.fingerprint_sync_reviews WHERE target_serial=?", [F::OFFICE]) === '1', 'three office tests started at once: one accepted, two refused');
$f->pass(F::OFFICE, 900);
$j = $f->drive(F::OFFICE, (int) $f->job()->id);
$ok($j->state === 'done' && count($office->writes) === 2, 'office copy verified: '.$j->last_result);

$seconds = (int) ($argv[1] ?? 150);
$n = $job();
$db->update('UPDATE adms.device_registry SET overlap_at=NULL');
$calls = [];
for ($i = 1; $i <= 10; $i++) {
    $sn = sprintf('SIMLOAD%06d', $i);
    if (! isset($f->id[$sn])) {
        $db->insert('INSERT INTO dbo.Device(DeviceSerialNumber,DeviceName) VALUES(?,?)', [$sn, "Load $i"]);
        $f->id[$sn] = (int) Device::query()->create(['name' => "Load $i", 'serial_number' => $sn, 'sn' => $sn, 'status' => 'active', 'ip_address' => '0.0.0.0', 'port' => 8000, 'api_token' => "sim-$sn"])->id;
    }
    $calls[] = ['do' => 'load', 'serial' => $sn, 'port' => $h->port, 'ip' => "203.0.113.".(100 + $i), 'users' => [], 'prints' => [], 'pin' => (string) (990300 + $i % 4), 'base' => strtotime('2026-12-20 06:00:00') + $i * 7200, 'seconds' => $seconds, 'pause' => 1050, 'poll' => true];
}
// The receiving terminal keeps punching during its own delivery.
$calls[] = ['serial' => F::DST, 'ip' => $dst->ip, 'pin' => '990061', 'poll' => false, 'pause' => 1500, 'base' => strtotime('2026-12-19 06:00:00')] + $calls[0];
Cache::store('file')->forget('fp-http-roster:'.$f->id[F::DST]);
$d0 = $deadlocks();
$log = $h->dir.'/storage/logs/laravel.log';
$size = filesize($log);
$group = $workers($calls, 2);
$real = microtime(true);
while (microtime(true) - $real < $seconds + 60) {
    $dst->poll();
    if (! preg_match('/^(pending|sent)_/', $f->job($n)->state)) {
        break;
    }
    sleep(3);
}
$took = (int) (microtime(true) - $real);
$out = $join($group);
$j = $f->job($n);
$ok($j->state === 'done' && $right($n) && $pushed($n) === 1, "delivery in real time (no simulated clock) under load: {$j->state} after $took s, one template");
$lost = [];
foreach ($calls as $k => $c) {
    $rows = (int) $one('SELECT COUNT(*) n FROM adms.attendance_logs WHERE device_id=? AND log_time>=? AND log_time<?', [$f->id[$c['serial']], date('Y-m-d\TH:i:s', $c['base'] - 86400), date('Y-m-d\TH:i:s', $c['base'] + 86400)]);
    if (! ($out[$k]['ok'] ?? false) || $rows !== $out[$k]['punches']) {
        $lost[] = "{$c['serial']}: sent ".json_encode($out[$k])." stored $rows";
    }
}
$total = array_sum(array_column($out, 'punches'));
$ok($lost === [], "11 terminals for $seconds s: $total punches, each stored exactly once, ".array_sum(array_column($out, 'retried')).' resent, slowest '.max(array_column($out, 'slowest_ms')).' ms'.implode('; ', $lost));
$ok($deadlocks() === $d0, 'deadlocks under load: '.($deadlocks() - $d0));
$ok(! array_filter($users, fn ($u, $p) => $dst->users[$p] !== $u, ARRAY_FILTER_USE_BOTH), 'the users who were on the terminal from the start are unchanged');
$text = (string) file_get_contents($log);
$ok(! array_filter(array_unique($src->prints), fn ($s) => str_contains($text, substr($s, 40, 60))), 'no template bytes in the log, including all database errors');

echo "\n{$h->checks} checks, ".count($h->failures)." failed\n";
foreach ($h->failures as $x) {
    echo "  - $x\n";
}
exit($h->failures ? 1 : 0);
