<?php

// The attendance promoter's saved position, tested against a real SQL Server.
//
//   CHECKPOINT_SQLSRV=127.0.0.1,14335 CHECKPOINT_SA_PASSWORD_FILE=/path \
//   [CHECKPOINT_OLD_ROOT=/checkout/of/f44a34f] [CHECKPOINT_RESTART="docker restart name"] \
//   php tests/AttendanceCheckpoint/run.php [--rows=120000] [--feed=120] [--rcsi] [suite ...]
//
// --feed: seconds during which reception keeps writing in the volume suite. With few rows and a long feed
//         the promoter works right behind open transactions; with many rows it measures volume.
//
// Suites: rules restart gaps retry overlap crash server reseed fallback deleted testuser latejoiner volume

use Tests\AttendanceCheckpoint\Lab;

require __DIR__.'/Lab.php';

$options = getopt('', ['rows:', 'feed:', 'rcsi'], $at);
$suites = array_slice($argv, $at) ?: ['rules', 'restart', 'gaps', 'retry', 'overlap', 'crash', 'server', 'reseed', 'fallback', 'deleted', 'testuser', 'latejoiner', 'volume'];
$rows = (int) ($options['rows'] ?? 120000);
$feed = (int) ($options['feed'] ?? 120);
$rcsi = isset($options['rcsi']);
$old = (string) getenv('CHECKPOINT_OLD_ROOT');
$lab = new Lab;

$position = fn (): int => (int) $lab->one("SELECT last_id FROM adms.attendance_checkpoints WHERE name='attendance-promoter'");
$newest = fn (): int => (int) $lab->one('SELECT MAX(id) FROM adms.attendance_logs');
$items = fn (string $where = '1=1'): int => (int) $lab->one("SELECT COUNT(*) FROM adms.attendance_checkpoint_items WHERE $where");
$count = fn (): int => (int) $lab->one('SELECT COUNT(*) FROM dbo.Attendance');
$stat = function (string $out, string $name): int {
    return preg_match("/^$name: (\d+)/m", $out, $m) ? (int) $m[1] : -1;
};
$has = fn (int $id): bool => (int) $lab->one("SELECT COUNT(*) FROM dbo.Attendance a JOIN adms.attendance_logs l ON l.employee_code=a.BadgeNumber
    AND DATEADD(hour,4,l.log_time)=a.VerifyTime WHERE l.id=$id") > 0;
/** One staged punch through its own connection, optionally left uncommitted. */
$punch = function (PDO $db, string $badge, int $second, string $base = '2026-12-21', string $cls = 'ok') use ($lab): int {
    $dev = (int) $lab->one("SELECT id FROM adms.devices WHERE serial_number='LABBRANCH3'");
    $id = (int) $db->query("SET NOCOUNT ON; INSERT adms.attendance_logs(device_id, employee_code, log_type, punch_state, verify_type, log_time, payload_hash, raw_payload, status, source, created_at, updated_at)
        VALUES($dev, '$badge', 'checkin', 'x', 'fingerprint', DATEADD(second, $second, '$base'), '".bin2hex(random_bytes(32))."', '{\"Status\":\"0\",\"Verify\":\"1\"}', 'processed', 'adms', SYSUTCDATETIME(), SYSUTCDATETIME());
        SELECT CAST(SCOPE_IDENTITY() AS bigint)")->fetchColumn();
    $db->exec("INSERT lab.expected VALUES($id, '$cls')");

    return $id;
};
$app = fn (): PDO => $lab->pdo('adms_v2_app');
$catchUp = function ($container) use ($position, $newest): string {
    for ($i = 0; $i < 200; $i++) {
        [$code, $out] = $container->promote();
        if ($code !== 0) {
            throw new RuntimeException($out);
        }
        if ($position() >= $newest()) {
            return $out;
        }
    }
    throw new RuntimeException('Never caught up.');
};

echo 'SQL Server ', $lab->pdo('sa', null, 'master')->query("SELECT CAST(SERVERPROPERTY('ProductVersion') AS varchar(40))")->fetchColumn(), ', READ_COMMITTED_SNAPSHOT ', $rcsi ? 'ON' : 'OFF', "\n";

$run = [];

$run['rules'] = function () use ($lab, $old, $stat, $catchUp, $items, $rcsi) {
    $signature = "SELECT BadgeNumber, CONVERT(varchar(23), VerifyTime, 126), DeviceSerialNumber, VerifyType, Status, COALESCE(Remark,'') FROM dbo.Attendance ORDER BY 1,2,3,5,6";
    $lab->provision($rcsi);
    $lab->script('docs/sql/adms-attendance-checkpoint.sql');
    $lab->check('the DBA script can run twice', (int) $lab->one('SELECT COUNT(*) FROM adms.attendance_checkpoints') === 1);
    $lab->stage(6000);
    $c = $lab->container();
    [$code, $dry] = $c->artisan(['adms:attendance-promote', '--limit=1000']);
    $lab->check('a run without --apply writes nothing and does not move the position', $code === 0 && $stat($dry, 'inserted') === 0 && $stat($dry, 'candidate') > 0
        && (int) $lab->one('SELECT last_id FROM adms.attendance_checkpoints') === 0 && $items() === 0);
    $catchUp($c);
    $lab->complete('6,000 rows of every kind');
    $left = [];
    foreach ($lab->db->query('SELECT CONCAT(i.kind, \'/\', i.reason), e.cls, COUNT(*) FROM adms.attendance_checkpoint_items i JOIN lab.expected e ON e.staged_id=i.first_id GROUP BY i.kind, i.reason, e.cls') as [$r, $cls, $n]) {
        $left["$cls>$r"] = (int) $n;
    }
    ksort($left);
    $lab->check('every unfinished punch is listed with its reason', $left === ['ambiguous>held/ambiguous_status' => 12, 'conflict>held/conflict' => 12, 'future>retry/future_time' => 12,
        'nobadge>held/missing_badge' => 12, 'noverify>held/unknown_verify' => 12, 'unknown>retry/unknown_employee' => 12], $left);
    $new = $lab->db->query($signature)->fetchAll();
    if ($old !== '') {
        $lab->provision($rcsi, false);
        $lab->stage(6000);
        $o = $lab->container($old);
        for ($i = 0; $i < 24; $i++) {
            $o->promote();
        }
        $was = $lab->db->query($signature)->fetchAll();
        $lab->check('the previous version writes exactly the same rows from the same input', $was === $new && count($was) > 5000, count($was).' rows compared');
    }
};

$run['restart'] = function () use ($lab, $stat, $catchUp, $position, $newest, $punch, $app, $has, $old, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(20000);
    $c = $lab->container();
    $catchUp($c);
    $at = $position();
    $c->destroy();
    $id = $punch($app(), '90001', 1);
    $c = $lab->container();
    [$code, $out, $s] = $c->promote();
    $lab->check('a new container reads only the one new punch', $code === 0 && $at === $id - 1 && $stat($out, 'read') === 1 && $stat($out, 'inserted') === 1 && $has($id), round($s, 2).' s');
    if ($old !== '') {
        $id = $punch($app(), '90002', 2);
        $o = $lab->container($old);
        $o->promote();
        $lab->check('for comparison, the previous version has not reached a new punch after its first cycle', ! $has($id));
        $c->promote();
    }
    $lab->complete('after replacing the container');
    $before = $position();
    [, $out] = $c->promote();
    $lab->check('an idle cycle reads nothing and saves nothing', $stat($out, 'read') === 0 && $position() === $before && $before === $newest());
};

$run['gaps'] = function () use ($lab, $catchUp, $punch, $app, $has, $items, $position, $stat, $rcsi, $old) {
    foreach ([true, false] as $snapshot) {
        $label = 'READ_COMMITTED_SNAPSHOT '.($snapshot ? 'ON' : 'OFF');
        $lab->provision($snapshot);
        $lab->stage(500);
        $c = $lab->container();
        $catchUp($c);
        $slow = $app();
        $slow->beginTransaction();
        $late = $punch($slow, '90010', 1);
        $fast = $app();
        $next = $punch($fast, '90011', 2);
        if ($snapshot) {
            $c->promote();
            $lab->check("$label: the punch behind an open transaction is promoted and the open one is noted", $has($next) && $position() === $next && $items("kind='gap' AND first_id=$late AND last_id=$late") === 1);
            $c->destroy();
            $c = $lab->container();
            $slow->commit();
        } else {
            $c->startWorker();
            sleep(4);
            $lab->check("$label: the promoter waits for the open transaction instead of passing it", $position() < $late);
            $slow->commit();
            sleep(4);
            $c->kill();
        }
        $c->promote();
        $lab->check("$label: the late commit arrives, also through a new container", $has($late) && $has($next) && $items("kind='gap' AND $late BETWEEN first_id AND last_id") === 0);
        $lab->complete($label);

        if ($snapshot && $old !== '') {
            $o = $lab->container($old);
            $o->promote();
            $o->promote();
            $o->promote();
            $slow->beginTransaction();
            $late = $punch($slow, '90012', 3);
            $punch($fast, '90013', 4);
            $o->promote();
            $slow->commit();
            $o->promote();
            $lab->check('for comparison, the previous version does not see the late commit again in the same container', ! $has($late));
            $c->promote();
            $lab->complete('the new version picks it up');
        }
    }
    // A rolled-back stretch, and a gap that is filled in the middle.
    $slow->beginTransaction();
    $a = $punch($slow, '90014', 5);
    $punch($slow, '90015', 6);
    $punch($slow, '90016', 7);
    $slow->rollBack();
    $punch($fast, '90017', 8);
    $c->promote();
    $lab->check('rolled-back ids are noted as one gap', $items("kind='gap' AND first_id=$a AND last_id=".($a + 2)) === 1);
    $dev = (int) $lab->one("SELECT id FROM adms.devices WHERE serial_number='LABBRANCH3'");
    $lab->sql("SET IDENTITY_INSERT adms.attendance_logs ON; INSERT adms.attendance_logs(id, device_id, employee_code, log_type, punch_state, verify_type, log_time, raw_payload, status, source)
        VALUES($a+1, $dev, '90018', 'checkin', 'x', 'fingerprint', '2026-12-21 02:00', '{\"Status\":\"0\",\"Verify\":\"1\"}', 'processed', 'adms'); SET IDENTITY_INSERT adms.attendance_logs OFF; INSERT lab.expected VALUES($a+1,'ok')");
    $c->promote();
    $lab->check('a row inside the gap is promoted and both ends stay watched', $has($a + 1) && $items("kind='gap' AND first_id=last_id AND first_id IN ($a, ".($a + 2).')') === 2);
    $lab->sql("UPDATE adms.attendance_checkpoint_items SET created_at=DATEADD(hour,-25,SYSUTCDATETIME()) WHERE kind='gap'");
    $c->promote();
    $lab->check('gaps are dropped after 24 hours', $items("kind='gap'") === 0);
};

$run['retry'] = function () use ($lab, $catchUp, $punch, $app, $has, $items, $stat, $count, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(1000);
    $c = $lab->container();
    $catchUp($c);
    $db = $app();
    $ids = [];
    for ($i = 0; $i < 72; $i++) {
        $ids[] = $punch($db, '26000', $i * 1800, '2026-12-01', 'unknown');
    }
    $c->promote();
    $c->destroy();
    $c = $lab->container();
    $lab->check('72 punches of an unregistered badge are kept, none reaches dbo', $items("reason='unknown_employee' AND first_id>=".$ids[0]) === 72 && ! $has($ids[0]));
    $n = $count();
    $c->promote();
    $lab->check('they stay there while the badge is missing', $count() === $n && $items("reason='unknown_employee' AND first_id>=".$ids[0]) === 72);
    [, $out] = $c->artisan(['adms:attendance-checkpoint']);
    $lab->check('the status command names the badge, device and number of punches', (bool) preg_match('/26000\s*\|\s*Lab 3\s*\|\s*72\s/', $out));
    $lab->sql("INSERT dbo.Employee(BadgeNumber, NAME) VALUES('26000', 'Synthetic late'); UPDATE lab.expected SET cls='ok' WHERE staged_id>=".$ids[0]."; UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()");
    $c->promote();
    $lab->check('after the badge is added they all arrive without a redeploy', $count() === $n + 72 && $items('first_id>='.$ids[0]) === 0);
    $soon = $punch($db, '90020', 0, (string) $lab->one("SELECT CONVERT(varchar(19), DATEADD(second, 303, SYSUTCDATETIME()), 126)"));
    $c->promote();
    $lab->check('a clock a little ahead: the punch waits', ! $has($soon) && $items("reason='future_time' AND first_id=$soon") === 1);
    sleep(6);
    $lab->sql('UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()');
    $c->promote();
    $lab->check('and arrives once its time is acceptable', $has($soon));
    $lab->complete('after retries');
    // One row that keeps failing must not stop the others.
    $bad = $punch($db, '26001', 1, '2026-12-01', 'unknown');
    $good = $punch($db, '26002', 2, '2026-12-01', 'unknown');
    $c->promote();
    $lab->sql("INSERT dbo.Employee(BadgeNumber) VALUES('26001'),('26002'); UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()");
    $lab->sql("CREATE TRIGGER dbo.lab_refuse ON dbo.Attendance AFTER INSERT AS IF EXISTS(SELECT 1 FROM inserted WHERE BadgeNumber='26001') THROW 50000, 'refused by the lab', 1");
    [$code] = $c->promote();
    $lab->check('a retry that fails is kept and does not stop the others', $code === 0 && ! $has($bad) && $has($good) && $items("first_id=$bad AND kind='retry' AND reason='error'") === 1);
    $lab->sql('DROP TRIGGER dbo.lab_refuse; UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()');
    $c->promote();
    $lab->check('it succeeds later', $has($bad));
};

$run['overlap'] = function () use ($lab, $position, $newest, $old, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(6000);
    $all = [$lab->container(), $lab->container(), $lab->container()];
    if ($old !== '') {
        $all[] = $lab->container($old);
    }
    foreach ($all as $c) {
        $c->startWorker();
    }
    // Four workers share the processor, so only a standstill counts as a failure, not a slow run.
    for ($at = -1, $moved = time(); $position() < $newest() && time() - $moved < 60; sleep(1)) {
        if ($position() !== $at) {
            $at = $position();
            $moved = time();
        }
    }
    sleep(3);
    foreach ($all as $c) {
        $c->kill();
    }
    $skipped = array_sum(array_map(fn ($c) => substr_count($c->log(), 'Another attendance promoter is running'), $all));
    $lab->check('three new workers'.($old !== '' ? ' and an old one' : '').' at once: only one at a time advances', $position() === $newest() && $skipped > 0, "$skipped cycles stood back");
    $lab->complete('overlapping containers');
};

$run['crash'] = function () use ($lab, $position, $count, $catchUp, $stat, $items, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(3000);
    $c = $lab->container();
    $lab->sql('DENY UPDATE ON adms.attendance_checkpoints TO adms_v2_app');
    [$code] = $c->promote();
    $n = $count();
    $lab->check('punches written but the position could not be saved: reported as a failure', $code !== 0 && $n > 0 && $position() === 0 && $items() === 0, "$n rows written");
    $lab->sql('REVOKE UPDATE ON adms.attendance_checkpoints TO adms_v2_app; GRANT UPDATE ON adms.attendance_checkpoints TO adms_v2_app; DENY INSERT ON adms.attendance_checkpoint_items TO adms_v2_app');
    [$code] = $c->promote();
    $lab->check('the list could not be saved: the position does not move either', $code !== 0 && $position() === 0 && $items() === 0);
    $lab->sql('REVOKE INSERT ON adms.attendance_checkpoint_items TO adms_v2_app; GRANT INSERT ON adms.attendance_checkpoint_items TO adms_v2_app');
    $c->destroy();
    $catchUp($lab->container());
    $lab->complete('after both failures');
    // The original table refuses one punch in the middle of a batch.
    $lab->stage(1000);
    $first = (int) $lab->one('SELECT MAX(id)-999 FROM adms.attendance_logs');
    $stop = $first + 120;
    $lab->sql("CREATE TRIGGER dbo.lab_refuse ON dbo.Attendance AFTER INSERT AS IF EXISTS(SELECT 1 FROM inserted i JOIN adms.attendance_logs l ON l.id=$stop AND l.employee_code=i.BadgeNumber
        AND DATEADD(hour,4,l.log_time)=i.VerifyTime) THROW 50000, 'refused by the lab', 1");
    [$code, $out] = $lab->container()->promote();
    $lab->check('a refused punch: the position stops exactly before it', $code !== 0 && $position() === $stop - 1, 'stopped at '.$position().', refused '.$stop);
    $lab->sql('DROP TRIGGER dbo.lab_refuse');
    $catchUp($lab->container());
    $lab->complete('after the refusal');
};

$run['server'] = function () use ($lab, $position, $newest, $catchUp, $rcsi) {
    $restart = (string) getenv('CHECKPOINT_RESTART');
    if ($restart === '') {
        echo "  skipped: CHECKPOINT_RESTART is not set\n";

        return;
    }
    $lab->provision($rcsi);
    $lab->stage(8000);
    $c = $lab->container();
    $c->startWorker();
    while ($position() < 1000) {
        usleep(200000);
    }
    $lab->sql('CHECKPOINT');
    exec($restart.' 2>&1', $ignored, $code);
    for ($i = 0; $i < 60; $i++) {
        sleep(1);
        try {
            $lab->db = $lab->pdo();
            break;
        } catch (PDOException) {
        }
    }
    $at = $position();
    $lab->check('SQL Server restarted in the middle; the position survived', $code === 0 && $at >= 1000 && $at < $newest(), $at.' of '.$newest());
    for ($i = 0; $i < 90 && $position() < $newest(); $i++) {
        sleep(1);
    }
    $failed = substr_count($c->log(), 'Original attendance promotion failed');
    $c->kill();
    $lab->check('the same worker continued by itself', $position() === $newest(), "$failed failed cycles during the restart");
    $lab->complete('after the server restart');
};

$run['reseed'] = function () use ($lab, $catchUp, $punch, $app, $has, $position, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(1500);
    $c = $lab->container();
    $catchUp($c);
    [$code, $out] = $c->artisan(['adms:attendance-checkpoint', '--rewind=100']);
    $n = $position();
    $catchUp($c);
    $lab->check('the position can be moved back by hand', $code === 0 && $n === 100);
    $lab->complete('after moving back');
    [$code] = $c->artisan(['adms:attendance-checkpoint', '--rewind=999999']);
    $lab->check('but not forward', $code !== 0 && $position() === 1500);
    $lab->sql('DELETE lab.expected; DELETE adms.attendance_logs; DBCC CHECKIDENT("adms.attendance_logs", RESEED, 0) WITH NO_INFOMSGS');
    $id = $punch($app(), '90030', 1);
    [, $out] = $c->promote();
    $lab->check('staging rebuilt with lower ids: detected, and the new punch is not skipped', $id < 1500 && $has($id) && str_contains($out, 'reading from the start again'));
};

$run['fallback'] = function () use ($lab, $punch, $app, $has, $stat, $catchUp, $rcsi) {
    $lab->provision($rcsi, false);
    $lab->stage(2000);
    $c = $lab->container();
    [$code, $out] = $c->promote();
    $lab->check('tables missing: one batch per cycle as before, with a warning', $code === 0 && $stat($out, 'read') === 250 && str_contains($out, 'kept in the container only'));
    [, $out] = $c->promote();
    $lab->check('tables missing: the container cursor still works', $stat($out, 'cursor_after_id') === 501, 'at '.$stat($out, 'cursor_after_id').'; row 14 is deleted and not read');
    $lab->script('docs/sql/adms-attendance-checkpoint.sql');
    $catchUp($c);
    $lab->complete('tables added while running');
};

$run['deleted'] = function () use ($lab, $catchUp, $old, $has, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(1000);
    $c = $lab->container();
    $catchUp($c);
    $id = 520;
    $lab->sql("DELETE a FROM dbo.Attendance a JOIN adms.attendance_logs l ON l.id=$id AND l.employee_code=a.BadgeNumber AND DATEADD(hour,4,l.log_time)=a.VerifyTime");
    $c->destroy();
    $c = $lab->container();
    $c->promote();
    $lab->check('a punch that someone removed from dbo stays removed after a redeploy', ! $has($id));
    if ($old !== '') {
        $o = $lab->container($old);
        for ($i = 0; $i < 4; $i++) {
            $o->promote();
        }
        $lab->check('for comparison, a redeploy of the previous version puts it back', $has($id));
    }
};

$run['testuser'] = function () use ($lab, $catchUp, $app, $items, $punch, $stat, $rcsi) {
    $lab->provision($rcsi);
    $lab->stage(1000);
    $c = $lab->container();
    $db = $app();
    $id = $punch($db, '505050', 1, '2026-12-20', 'office');
    $inDbo = fn (): int => (int) $lab->one("SELECT COUNT(*) FROM dbo.Attendance WHERE BadgeNumber='505050'");
    // As it stands in production today: not excluded, only unknown.
    for ($i = 0; $i < 5; $i++) {
        $c->artisan(['adms:attendance-promote', '--apply', '--limit=1000'], ['LEGACY_SQLSRV_ATTENDANCE_EXCLUDED_BADGES' => 'none']);
    }
    $lab->check('without the exclusion the test user waits in the list like any unknown badge', $items("first_id=$id AND kind='retry'") === 1);
    $lab->sql("INSERT dbo.Employee(BadgeNumber, NAME) VALUES('505050', 'Terminal test'); UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()");
    $c->promote();
    $later = $punch($db, '505050', 2, '2026-12-20', 'office');
    $c->promote();
    $lab->check('with it nothing is promoted, even though the badge was added to dbo.Employee', $inDbo() === 0 && $items("first_id IN ($id, $later)") === 0);
    $lab->check('its rows in adms are untouched', (int) $lab->one("SELECT COUNT(*) FROM adms.attendance_logs WHERE employee_code='505050' AND deleted_at IS NULL") === 2);
    [, $out] = $c->artisan(['tinker', '--execute='.<<<'PHP'
        config(["legacy_attendance.attendance_write_all_registered" => true]);
        $row = fn ($badge, $s) => ["employee_code" => $badge, "log_time" => Carbon\CarbonImmutable::parse("2026-12-20 05:00:00")->addSeconds($s), "raw_payload" => ["Status" => "0", "Verify" => "1"], "log_type" => "checkin", "verify_type" => "fingerprint"];
        $device = App\Models\Device::where("serial_number", "LABBRANCH3")->first();
        echo "mixed:", app(App\Services\LegacyAttendanceWriter::class)->persist($device, collect([$row("505050", 1), $row("90001", 2)])), ";alone:", app(App\Services\LegacyAttendanceWriter::class)->persist($device, collect([$row("505050", 3)])), ";";
        PHP]);
    $lab->check('a direct upload that contains it writes the other punch only', str_contains($out, 'mixed:1;alone:0;') && $inDbo() === 0, trim($out));
    $lab->sql("INSERT dbo.Attendance(BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status) VALUES('505050', '2026-12-21 08:00', 'LABBRANCH3', 'FingerPrint', 'Check-In'), ('90001', '2026-12-21 08:00', 'LABBRANCH3', 'FingerPrint', 'Check-In')");
    $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000']);
    $lab->check('even a row typed into dbo by hand is not collected for ZenHR', (int) $lab->one("SELECT COUNT(*) FROM adms.zenhr_attendance_outbox WHERE badge_number='505050'") === 0
        && (int) $lab->one("SELECT COUNT(*) FROM adms.zenhr_attendance_outbox WHERE badge_number='90001' AND punched_at_local='2026-12-21 08:00'") === 1);
};

/** The ZenHR sender with a stand-in for ZenHR: every request is answered in this process and recorded. */
$zenhr = <<<'PHP'
    app()->bind(App\Services\ZenHrOAuthService::class, fn () => new class { public function getUsableAccessToken() { return "x"; } });
    config(["zenhr.attendance_post_enabled" => true]);
    $known = %s; $sent = [];
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($known, &$sent) {
        if ($request->method() === "GET") return Http::response(["data" => $known, "pagination" => ["total_entries" => count($known), "total_pages" => 1]]);
        foreach ($request["attendance_details"] as $d) $sent[] = $d["employee_id"]." ".$d["request_time"]." ".$d["request_type"];
        return Http::response([], 202);
    });
    $sender = app(App\Services\ZenHrLegacyAttendanceSender::class);
    $posts = 0; $unmatched = 0;
    while (true) { $plan = $sender->preview(15); $unmatched = $plan["no_employee_mapping"]; if ($plan["selected"] === []) break; if (! $sender->send($plan["selected"])["accepted"]) { break; } $posts++; }
    echo "RESULT".json_encode(["posts" => $posts, "unmatched" => $unmatched, "sent" => $sent])."END";
    PHP;

$run['latejoiner'] = function () use ($lab, $app, $rcsi, $old, $zenhr, $catchUp, $items) {
    // A badge that has been punching for weeks before it is added to dbo.Employee, on the version in production.
    foreach (array_filter(['previous version' => $old, 'this version' => $lab->root]) as $label => $root) {
        $isOld = $root === $old;
        $lab->provision($rcsi, ! $isOld);
        $lab->stage(3000);
        $db = $app();
        $dev = (int) $lab->one("SELECT id FROM adms.devices WHERE serial_number='LABBRANCH3'");
        // 72 punches spread over other people's rows: out on the first day, in on the last, both on 35 days between.
        $n = 0;
        $put = function (string $local, int $type, string $badge) use ($db, $dev, $lab, &$n) {
            $id = $db->query("SET NOCOUNT ON; INSERT adms.attendance_logs(device_id, employee_code, log_type, punch_state, verify_type, log_time, payload_hash, raw_payload, status, source, created_at, updated_at)
                VALUES($dev, '$badge', '".($type ? 'checkout' : 'checkin')."', 'x', 'fingerprint', DATEADD(hour, -4, '$local'), '".bin2hex(random_bytes(32))."', '{\"Status\":\"$type\",\"Verify\":\"1\"}', 'processed', 'adms', SYSUTCDATETIME(), SYSUTCDATETIME());
                SELECT CAST(SCOPE_IDENTITY() AS bigint)")->fetchColumn();
            $lab->sql("INSERT lab.expected VALUES($id, '".($badge === '36459' ? 'unknown' : 'ok')."')");
            $n += $badge === '36459' ? 1 : 0;
        };
        $wanted = [];
        for ($d = 0; $d < 37; $d++) {
            $day = date('Y-m-d', strtotime("2026-11-15 +$d days"));
            foreach ([['14:0'.($d % 6).':1'.($d % 10), 0], ['23:0'.($d % 6).':2'.($d % 10), 1]] as [$time, $type]) {
                if (($d === 0 && $type === 0) || ($d === 36 && $type === 1)) {
                    continue;
                }
                $put("$day $time", $type, '36459');
                $wanted[] = "$day $time $type";
                $put("$day $time", $type, (string) (90000 + $d));
            }
        }
        $c = $lab->container($root);
        for ($i = 0; $i < 6; $i++) {
            $c->artisan(['adms:attendance-promote', '--apply', '--limit=1000']);
        }
        // Everything so far belongs to the past of this test: collect only what follows.
        $lab->sql('UPDATE adms.zenhr_attendance_cursors SET last_dbo_id=(SELECT MAX(Id) FROM dbo.Attendance)');
        $others = fn () => $lab->one("SELECT CONCAT(COUNT(*), '/', CHECKSUM_AGG(CHECKSUM(Id, BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status, InsertDate))) FROM dbo.Attendance WHERE BadgeNumber<>'36459'");
        $mine = fn (): array => array_column($lab->db->query("SELECT CONCAT(CONVERT(varchar(19), VerifyTime, 120), ' ', CASE Status WHEN 'Check-In' THEN 0 WHEN 'Check-Out' THEN 1 ELSE 9 END) FROM dbo.Attendance WHERE BadgeNumber='36459' ORDER BY VerifyTime")->fetchAll(), 0);
        $before = $others();
        $lab->check("$label: 72 punches, none in dbo while the badge is unknown", $n === 72 && $mine() === []);
        // Someone deleted a punch of another person by hand. Only the approved badge may be touched.
        $lab->sql("DELETE TOP (1) FROM dbo.Attendance WHERE BadgeNumber='90005'");
        $before = $others();
        $writer = $lab->pdo('adms_attendance_writer');
        $r = $writer->query("SET NOCOUNT ON; EXEC adms.register_device_employee @badge=N'36459', @name=N'Synthetic Person', @serial=N'LABBRANCH3'")->fetch();
        $again = $writer->query("SET NOCOUNT ON; EXEC adms.register_device_employee @badge=N'36459', @name=N'Synthetic Person', @serial=N'LABBRANCH3'")->fetch();
        $lab->check("$label: registration adds the badge once", $r[0] === 'registered' && $again[0] === 'existing' && (int) $lab->one("SELECT COUNT(*) FROM dbo.Employee WHERE BadgeNumber='36459'") === 1);
        if ($isOld) {
            $c->artisan(['adms:attendance-promote', '--apply', '--limit=1000']);
            $lab->check("$label: the old punches do not follow by themselves", $mine() === []);
            $code = str_replace('"BADGE"', '"36459"', (string) file_get_contents(__DIR__.'/promote-badge.txt'));
            [, $dry] = $c->artisan(['tinker', '--execute='.$code]);
            $lab->check("$label: trial run finds 72 and writes nothing", str_contains($dry, '"candidate":72') && $mine() === [], trim($dry));
            $code = str_replace('$apply = false', '$apply = true', $code);
            [, $out] = $c->artisan(['tinker', '--execute='.$code]);
            [, $second] = $c->artisan(['tinker', '--execute='.$code]);
            $lab->check("$label: the run writes 72, a second run writes none", str_contains($out, '"inserted":72') && str_contains($second, '"inserted":0,"already_present":72'), trim($second));
        } else {
            $lab->sql('UPDATE adms.attendance_checkpoint_items SET next_at=SYSUTCDATETIME()');
            $c->promote();
            $lab->check("$label: they follow by themselves", count($mine()) === 72 && $items("reason='unknown_employee' AND first_id>3000") === 0);
        }
        $lab->check("$label: times and in/out are the originals", $mine() === $wanted);
        $lab->check("$label: no row of anyone else changed", $others() === $before);
        $box = ['ZENHR_OUTBOX_CUTOFF_LOCAL' => '2026-11-12 00:00:00'];
        $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000'], $box);
        $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000'], $box);
        $ask = function (string $known) use ($c, $zenhr): array {
            [, $out] = $c->artisan(['tinker', '--execute='.sprintf($zenhr, $known)]);

            return preg_match('/RESULT(.*)END/s', $out, $m) ? json_decode($m[1], true) : ['error' => substr($out, 0, 400)];
        };
        $none = $ask('[["id" => 5, "employment_number" => "11111"]]');
        $lab->check("$label: if ZenHR does not know the number, nothing is sent and all 72 wait", ($none['posts'] ?? -1) === 0 && $none['unmatched'] === 72, $none);
        $two = $ask('[["id" => 5, "employment_number" => "36459"], ["id" => 6, "employment_number" => "36459"]]');
        $lab->check("$label: if two people have the number, nothing is sent", ($two['posts'] ?? -1) === 0);
        $sent = $ask('[["id" => 5, "employment_number" => "36459"]]');
        $lab->check("$label: ZenHR receives each punch once, in 5 batches, with its time and type", ($sent['posts'] ?? -1) === 5 && $sent['sent'] === array_map(fn ($w) => "5 $w", $wanted), $sent['error'] ?? null);
        $more = $ask('[["id" => 5, "employment_number" => "36459"]]');
        $lab->check("$label: asking again sends nothing", ($more['posts'] ?? -1) === 0 && $more['sent'] === []);
        if ($isOld) {
            $lab->script('docs/sql/adms-attendance-checkpoint.sql');
            $c = $lab->container();
            $catchUp($c);
            for ($i = 0; $i < 3; $i++) {
                $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000'], $box);
            }
            $more = $ask('[["id" => 5, "employment_number" => "36459"]]');
            $lab->check('installing this version afterwards repeats nothing, in dbo or in ZenHR', $mine() === $wanted && $lab->compare()['duplicate'] === 0 && ($more['posts'] ?? -1) === 0);
        }
    }
};

$run['volume'] = function () use ($lab, $rows, $position, $newest, $count, $items, $stat, $punch, $app, $has, $old, $rcsi, $catchUp, $feed) {
    $lab->provision($rcsi);
    $lab->history(700000);
    $lab->stage($rows);
    $base = (int) $lab->one('SELECT MAX(Id) FROM dbo.Attendance');
    $sum = fn () => $lab->one("SELECT CHECKSUM_AGG(CHECKSUM(Id, BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status, InsertDate, Remark)) FROM dbo.Attendance WHERE Id<=$base");
    $sumBefore = $sum();
    $devices = $lab->db->query('SELECT id FROM adms.devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    printf("  %s staged rows, %s older rows in dbo.Attendance\n", number_format($rows), number_format($base));

    // Containers are cut off at random moments while reception keeps writing.
    $feeders = [];
    for ($w = 1; $w <= 4; $w++) {
        $p = proc_open([PHP_BINARY, __DIR__.'/feeder.php'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        [$dsn, $user, $password] = $lab->credentials();
        fwrite($pipes[0], json_encode([$dsn, $user, $password, $w, $feed, 3000, $devices]));
        fclose($pipes[0]);
        $feeders[] = [$p, $pipes[1]];
    }
    mt_srand(7);
    $start = microtime(true);
    $kills = $containers = $back = $rereadMax = 0;
    $last = 0;
    do {
        $c = $lab->container();
        $containers++;
        $c->startWorker();
        usleep(mt_rand(1500, 9000) * 1000);
        $c->destroy();
        $kills++;
        $now = $position();
        $back += $now < $last ? 1 : 0;
        $last = $now;
        $done = $now >= $newest() && microtime(true) - $start > $feed + 5;
    } while (! $done && microtime(true) - $start < 5400);
    $fed = ['committed' => 0, 'rolled_back_transactions' => 0];
    foreach ($feeders as [$p, $pipe]) {
        foreach (json_decode(stream_get_contents($pipe), true) as $k => $v) {
            $fed[$k] += $v;
        }
        proc_close($p);
    }
    $lab->check('reception kept writing meanwhile, with overlapping and rolled-back transactions', $fed['committed'] > $feed && $fed['rolled_back_transactions'] > 0, $fed);
    $lab->check("$kills containers killed at random moments; the position never went back", $back === 0 && $done, round(microtime(true) - $start).' s');
    $c = $lab->container();
    $catchUp($c);
    $c->promote();
    $lab->complete('volume');
    $lab->check('older rows of dbo.Attendance are unchanged', $sum() === $sumBefore);
    for ($i = 0; $i < 600; $i++) {
        // Only the punches written during the test: collecting the whole history says nothing more and takes an hour.
        [$code, $out] = $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000']);
        if ($code !== 0) {
            throw new RuntimeException($out);
        }
        if ((int) $lab->one('SELECT last_dbo_id FROM adms.zenhr_attendance_cursors') >= (int) $lab->one("SELECT MAX(Id) FROM dbo.Attendance WHERE VerifyTime>='2026-12-20'")) {
            break;
        }
    }
    $z = [(int) $lab->one('SELECT COUNT(*) FROM adms.zenhr_attendance_outbox'),
        (int) $lab->one("SELECT COUNT(*) FROM (SELECT DISTINCT BadgeNumber, VerifyTime FROM dbo.Attendance WHERE COALESCE(Remark,'')<>'history' AND VerifyTime>='2026-12-20') x"),
        (int) $lab->one("SELECT COUNT(*) FROM adms.zenhr_attendance_outbox WHERE delivery_state NOT IN ('pending','needs_review')")];
    $lab->check('ZenHR outbox: one entry for each punch, none sent', $z[0] === $z[1] && $z[2] === 0, $z);

    // How long a punch waits after a redeploy, with this many staged rows.
    $c->destroy();
    $id = $punch($app(), '90040', 1);
    $c = $lab->container();
    [, $out, $s] = $c->promote();
    $lab->check('redeploy with '.number_format($newest()).' staged rows: the next punch arrives in the first cycle', $has($id) && $stat($out, 'read') === 1, round($s, 2).' s');
    $times = [];
    for ($i = 0; $i < 5; $i++) {
        $times[] = $c->promote()[2];
    }
    $boot = $c->artisan(['--version'])[2];
    printf("  idle cycle %.2f s, of which starting PHP %.2f s\n", array_sum($times) / 5, $boot);
    // The first deployment of this version starts at 0 with everything already in dbo.
    $c->artisan(['adms:attendance-checkpoint', '--rewind=0']);
    $cycles = 0;
    $first = microtime(true);
    while ($position() < $newest()) {
        $c->promote();
        $cycles++;
    }
    $lab->check('first run after installing it: one full check of everything', true, sprintf('%s rows in %.0f s, %d cycles', number_format($newest()), microtime(true) - $first, $cycles));
    $lab->complete('after the full check');
    if ($old !== '') {
        $o = $lab->container($old);
        $o->promote();
        [, $out, $s] = $o->promote();
        printf("  for comparison, the previous version: 250 rows in %.1f s plus a pause of 30 s, so %s rows take about %.0f minutes after every redeploy\n",
            $s, number_format($newest()), $newest() / 250 * ($s + 30) / 60);
    }
};

$started = microtime(true);
foreach ($suites as $name) {
    echo "\n$name\n";
    try {
        $run[$name]();
    } catch (Throwable $e) {
        $lab->check("$name stopped: ".$e->getMessage().' at line '.$e->getLine(), false);
    }
}
printf("\n%d checks, %d failed, %.0f s\n", $lab->checks, count($lab->failures), microtime(true) - $started);
exec('rm -rf '.escapeshellarg($lab->dir));
exit($lab->failures ? 1 : 0);
