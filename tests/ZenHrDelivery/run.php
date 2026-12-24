<?php

/**
 * Delivery to ZenHR on a disposable SQL Server, with a stand-in for ZenHR that keeps its own books.
 * Every cycle is the real command of the worker in a new process. Synthetic people only; no address outside is contacted.
 *
 *   CHECKPOINT_SQLSRV=127.0.0.1,14335 CHECKPOINT_SA_PASSWORD_FILE=/tmp/lab.pw php tests/ZenHrDelivery/run.php
 */

use Tests\AttendanceCheckpoint\Lab;

require __DIR__.'/../AttendanceCheckpoint/Lab.php';

$lab = new Lab;
$lab->provision(true);
$c = $lab->container();
$books = $lab->dir.'/zenhr.json';
$sendEnv = ['ZENHR_ATTENDANCE_AUTO_SEND' => 'true', 'ZENHR_ATTENDANCE_POST_ENABLED' => 'true', 'ZENHR_OUTBOX_AUTO_COLLECT' => 'true', 'ZENHR_OUTBOX_CUTOFF_LOCAL' => '2026-11-12 00:00:00', 'LAB_BOOKS' => $books, 'LEGACY_SQLSRV_BROWSER_ENABLED' => 'true'];

/** The stand-in. "mode" is taken from the books for each POST: a list of answers, then "ok". */
$prelude = <<<'PHP'
app()->bind(App\Services\ZenHrOAuthService::class, fn () => new class { public function getUsableAccessToken() { $b = json_decode(file_get_contents(getenv("LAB_BOOKS")), true); if ($b["token"] ?? false) throw new RuntimeException("ZenHR token refresh failed (HTTP 500)"); return "x"; } });
Http::preventStrayRequests();
Http::fake(function ($r) {
    $f = getenv("LAB_BOOKS"); $b = json_decode(file_get_contents($f), true); $answer = fn ($x, $s) => Http::response($x, $s);
    $save = function () use (&$b, $f) { file_put_contents($f, json_encode($b)); };
    if ($r->method() === "GET" && str_contains($r->url(), "/employees")) {
        $data = array_map(fn ($n, $id) => ["id" => $id, "employment_number" => str_starts_with($n, "none") ? null : $n], array_keys($b["people"]), $b["people"]);
        return $answer(["data" => $data, "pagination" => ["total_entries" => count($data), "total_pages" => 1]], 200);
    }
    if ($r->method() === "GET") {
        parse_str(parse_url($r->url(), PHP_URL_QUERY), $q); $b["gets"]++; $save();
        if ($b["look"] === "down") return $answer([], 500);
        $id = (int) $q["filter"]["employee_id"][0]; $days = [];
        if (($q["include"][0] ?? "") !== "attendance_record.attendance_details") return $answer(["data" => []], 200);
        foreach ($b["punches"] as [$e, $t, $k]) if ($e === $id && substr($t, 0, 10) >= $q["filter"]["attendance_date"]["from"] && substr($t, 0, 10) <= $q["filter"]["attendance_date"]["to"]) $days[substr($t, 0, 10)][] = ["id" => "1", "request_time" => (new DateTime($t, new DateTimeZone($b["zone"])))->getTimestamp(), "request_type" => $k ? "out" : "in", "created_at" => 1798113825, "at" => null];
        return $answer(["data" => array_map(fn ($d, $l) => ["id" => 1, "employee" => ["id" => $id], "attendance_date" => $d, "entry_time" => min(array_column(array_filter($b["punches"], fn ($p) => $p[0] === $id && str_starts_with($p[1], $d)), 1)), "clocking_times" => null, "created_at" => 1798113825] + ($b["look"] === "bare" ? [] : ["attendance_details" => $l]), array_keys($days), $days)], 200);
    }
    $list = $r["attendance_details"]; $b["posts"][] = count($list); $mode = array_shift($b["mode"]) ?? "ok";
    $store = function (array $l) use (&$b) { foreach ($l as $d) $b["punches"][] = [$d["employee_id"], $d["request_time"], $d["request_type"]]; };
    if ($mode === "ok" && array_filter($list, fn ($d) => in_array($d["employee_id"], $b["bad"], true))) $mode = $b["badcode"];
    if (is_int($mode)) { $save(); return $answer(["message" => "Validation failed", "details" => "employee_id is invalid"], $mode); }
    if (in_array($mode, ["ok", "lost", "partly", "crash"], true)) $store($mode === "partly" ? array_slice($list, 0, intdiv(count($list), 2)) : $list);
    $save();
    if ($mode === "crash" || $mode === "crash_before") posix_kill(getmypid(), SIGKILL);
    if ($mode === "refused_connection") throw new Illuminate\Http\Client\ConnectionException("cURL error 7: Failed to connect to aiapi.zenhr.com port 443");
    if ($mode !== "ok") throw new Illuminate\Http\Client\ConnectionException("cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received");
    return $answer(["message" => "Processing"], 202);
});
PHP;
$people = [];
foreach (range(0, 39) as $i) {
    $people[(string) (90000 + $i)] = 5000 + $i;
}
$put = fn (array $x) => file_put_contents($books, json_encode($x + json_decode((string) @file_get_contents($books), true) + ['people' => $people, 'mode' => [], 'bad' => [], 'badcode' => 422, 'punches' => [], 'posts' => [], 'gets' => 0, 'look' => 'ok', 'zone' => 'UTC', 'token' => false]));
file_put_contents($books, '{}');
$put([]);
$get = fn (string $k) => json_decode((string) file_get_contents($books), true)[$k];
$run = function (string $code) use ($c, $prelude, $sendEnv): string {
    [, $out] = $c->artisan(['tinker', '--execute='.$prelude.$code], $sendEnv);

    return trim($out);
};
$cycle = function (int $n = 1) use ($run): string {
    $out = '';
    for ($i = 0; $i < $n; $i++) {
        $out .= $run('Artisan::call("adms:zenhr-auto-send"); echo Artisan::output();')."\n";
    }

    return $out;
};
$pass = fn (int $minutes) => $lab->sql("UPDATE adms.zenhr_attendance_outbox SET last_attempt_at=DATEADD(minute,-$minutes,last_attempt_at), updated_at=DATEADD(minute,-$minutes,updated_at), delivered_at=DATEADD(minute,-$minutes,delivered_at)");
$rows = fn (string $where) => array_column($lab->db->query("SELECT delivery_state, COUNT(*) FROM adms.zenhr_attendance_outbox WHERE $where GROUP BY delivery_state ORDER BY 1")->fetchAll(), 1, 0);
$state = fn (string $where = '1=1') => array_map('intval', $rows($where));
$n = 0;
/** Punches of several people into dbo, then collected by the real command. */
$punch = function (array $badges, string $status = 'Check-In') use ($lab, $c, $sendEnv, &$n) {
    foreach ($badges as $b) {
        $at = date('Y-m-d H:i:s', strtotime('2026-12-20 06:00:00') + 61 * ++$n);
        $lab->sql("INSERT dbo.Attendance(BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status, InsertDate) VALUES('$b', '$at', 'LABBRANCH3', 'FP', '$status', GETDATE())");
    }
    $c->artisan(['adms:zenhr-outbox', '--apply', '--limit=1000'], $sendEnv);
};
/** What ZenHR holds against what dbo holds, for people ZenHR knows. */
$balance = function () use ($lab, $get, $people) {
    $want = array_map(fn ($r) => $people[$r[0]].' '.$r[1], $lab->db->query("SELECT BadgeNumber, CONVERT(varchar(19), VerifyTime, 120) FROM dbo.Attendance WHERE Status IN ('Check-In','Check-Out') AND BadgeNumber IN ('".implode("','", array_keys($people))."')")->fetchAll());
    $have = array_map(fn ($p) => $p[0].' '.$p[1], $get('punches'));
    sort($want);
    sort($have);

    return ['missing' => count(array_diff($want, $have)), 'twice' => count($have) - count(array_unique($have)), 'foreign' => count(array_diff($have, $want))];
};
$even = ['missing' => 0, 'twice' => 0, 'foreign' => 0];
$ids = fn (int $from, int $to) => array_map('strval', range(90000 + $from, 90000 + $to));

echo "\n[1] Ordinary days\n";
$punch($ids(0, 19));
$out = $cycle(2);
$lab->check('20 punches in two batches of at most 15', $get('posts') === [15, 5] && $balance() === $even && $state() === ['sent' => 20], $get('posts'));
$put(['people' => $people + ['none1' => 7001, 'none2' => 7002]]);
$punch($ids(0, 3));
$out = $cycle();
$lab->check('two ZenHR employees without a number do not stop delivery', $balance() === $even && $state('delivery_state<>\'sent\'') === [], trim($out));

echo "\n[2] People ZenHR does not know\n";
$punch(['36464', '36464', '36466', ...$ids(0, 1)]);
$cycle();
$lab->check('the others are delivered, these wait', $state("badge_number LIKE '3646%'") === ['pending' => 3] && $balance() === $even);
$lab->sql("INSERT adms.zenhr_attendance_outbox(event_key,source_kind,source_id,badge_number,device_serial,punched_at_local,direction,delivery_state) SELECT CONVERT(char(64), HASHBYTES('SHA2_256', CAST(value AS varchar(20))), 2), 'dbo', 9000000+value, '36464', 'LABBRANCH3', DATEADD(second, value, '2026-11-20'), 'check-in', 'pending' FROM GENERATE_SERIES(1,6000)");
$punch($ids(2, 6));
$out = $cycle();
$lab->check('6,000 waiting punches of unknown people do not stop delivery either', $balance() === $even, trim($out));
$lab->sql("DELETE FROM adms.zenhr_attendance_outbox WHERE source_id>=9000000");
$seen = json_decode($run('$o = app(App\Services\ZenHrDeliveryStatus::class)->overview(); echo json_encode([array_map(fn ($u) => [$u["badge"], $u["punches"]], $o["unmatched"]), $o["queue"], $o["state"]]);'), true);
$lab->check('the page names them and does not count them as a queue', $seen === [[['36464', 2], ['36466', 1]], 0, 'running'], $seen);
$put(['people' => ['36464' => 6464] + $people]);
$cycle();
$lab->check('added in ZenHR later: the waiting punches follow by themselves', $state("badge_number='36464'") === ['sent' => 2] && count(array_filter($get('punches'), fn ($p) => $p[0] === 6464)) === 2);
$put(['people' => $people, 'punches' => array_values(array_filter($get('punches'), fn ($p) => $p[0] !== 6464))]);

foreach ([422, 404, 400] as $code) {
    echo "\n[3] ZenHR refuses a whole batch because of one person (HTTP $code)\n";
    $bad = (string) (90020 + $code % 7);
    $put(['bad' => [$people[$bad]], 'badcode' => $code, 'posts' => []]);
    $punch([...$ids(0, 5), $bad, ...$ids(6, 11)]);
    $before = array_sum($state("delivery_state='sent'"));
    $cycle();
    $lab->check('nobody is marked as delivered', array_sum($state("delivery_state='sent'")) === $before && ($state()['unknown'] ?? 0) === 13);
    $punch($ids(12, 16));
    $cycle(3);
    $lab->check('new punches of other people keep going out', $state("badge_number IN ('90012','90013','90014','90015','90016') AND delivery_state<>'sent'") === []);
    $pass(16);
    $out = $cycle(4);
    $left = $state("delivery_state<>'sent' AND badge_number LIKE '90%'");
    $b = $balance();
    $lab->check('the 12 good ones arrive once, only the bad one stays, with its reason', $left === ['failed' => 1] && $b === ['missing' => 1, 'twice' => 0, 'foreign' => 0]
        && str_starts_with((string) $lab->one("SELECT last_error_code FROM adms.zenhr_attendance_outbox WHERE delivery_state='failed'"), "HTTP_$code Validation failed"), [$left, $b, $get('posts')]);
    $posts = count($get('posts'));
    $pass(120);
    $cycle(3);
    $lab->check('it is not sent over and over', count($get('posts')) === $posts);
    $put(['bad' => []]);
    $pass(24 * 60);
    $cycle(2);
    $lab->check('corrected in ZenHR: the daily attempt delivers it', $balance() === $even && $state("badge_number LIKE '90%' AND delivery_state<>'sent'") === []);
}

echo "\n[4] No answer\n";
foreach (['lost' => 'ZenHR had stored all of them', 'timeout' => 'ZenHR had stored none', 'partly' => 'ZenHR had stored half', 503 => 'server error, nothing stored'] as $mode => $label) {
    // Both readings of ZenHR's number for a time.
    $put(['mode' => [$mode], 'posts' => [], 'zone' => in_array($mode, ['lost', 503], true) ? 'Asia/Dubai' : 'UTC']);
    $punch($ids(0, 9));
    $cycle();
    $u = $state()['unknown'] ?? 0;
    $punch($ids(10, 12));
    $cycle();
    $paused = $get('posts') === [10];
    $pass(6);
    $cycle(2);
    $rest = $state("badge_number IN ('90010','90011','90012') AND delivery_state<>'sent'") === [];
    $early = $state()['unknown'] ?? 0;
    $pass(16);
    $cycle(3);
    $lab->check("$label: none lost, none twice", $u === 10 && $early === 10 && $balance() === $even && ($state()['unknown'] ?? 0) === 0, [$balance(), $get('posts')]);
    $lab->check('  others wait five minutes, then one goes first and the rest follow', $paused && $rest);
}
$put(['mode' => ['refused_connection', 401, 403, 429], 'posts' => []]);
$punch($ids(0, 9));
foreach ([3, 11, 11, 3] as $minutes) {
    $cycle();
    $pass($minutes);
}
$lab->check('no connection, 401, 403, 429: back to the queue, the punches are not blamed', $state("attempts=0 AND delivery_state='pending' AND badge_number LIKE '90%'") === ['pending' => 10], $get('posts'));
$cycle(2);
$lab->check('  and delivered once afterwards', $balance() === $even && $get('posts') === [10, 1, 1, 1, 1, 9], $get('posts'));

echo "\n[5] ZenHR cannot be asked\n";
foreach (['down' => 'no answer to the question', 'bare' => 'answers without single punches'] as $look => $label) {
    $lab->sql('SELECT 1');
    $run('Cache::store("file")->forget("zenhr-punch-check-understood");');
    $put(['look' => $look, 'mode' => ['timeout'], 'posts' => []]);
    $punch($ids(0, 4));
    $cycle();
    $pass(16);
    $cycle(2);
    $punch($ids(5, 9));
    $cycle(2);
    $lab->check("$label: nothing is sent again on a guess, others continue", ($state()['unknown'] ?? 0) === 5 && $balance() === ['missing' => 5, 'twice' => 0, 'foreign' => 0], [$state(), $get('posts')]);
    $put(['look' => 'ok']);
    $pass(16);
    $cycle(3);
    $lab->check('  settled when ZenHR can be asked again', $balance() === $even && ($state()['unknown'] ?? 0) === 0);
}

echo "\n[6] Restart in the middle of sending\n";
foreach (['crash' => 'after ZenHR stored them', 'crash_before' => 'before'] as $mode => $label) {
    $put(['mode' => [$mode], 'posts' => []]);
    $punch($ids(0, 4));
    $cycle();
    $in = $state()['inflight'] ?? 0;
    $punch($ids(5, 7));
    $pass(6);
    $cycle(2);
    $pass(16);
    $cycle();
    $pass(16);
    $cycle(3);
    $lab->check("$label: none lost, none twice", $in === 5 && $balance() === $even && $state("badge_number LIKE '90%' AND delivery_state<>'sent'") === [], [$in, $balance(), $state()]);
}
$put(['token' => true]);
$punch($ids(0, 2));
$cycle();
$lab->check('no token: nothing is claimed or marked', $state("badge_number LIKE '90%' AND delivery_state<>'sent'") === ['pending' => 3] && $lab->one("SELECT COUNT(*) FROM adms.zenhr_attendance_outbox WHERE delivery_state='pending' AND attempts>0") == 0);
$put(['token' => false]);
$cycle();
$lab->check('  delivered at the next cycle', $balance() === $even);

echo "\n[7] Everything is refused\n";
$put(['bad' => array_values($people), 'posts' => []]);
$punch($ids(0, 29));
$cycle(12);
$hour = count($get('posts'));
$lab->check('a general fault does not mark one person after another: pause after a few', $hour <= 12 && ($state()['pending'] ?? 0) >= 10, [$hour, $state()]);
$put(['bad' => []]);
for ($i = 0; $i < 12; $i++) {
    $pass(16);
    $cycle(2);
}
$pass(24 * 60);
$cycle(8);
$lab->check('  after the correction everything arrives once', $balance() === $even, [$balance(), $state()]);

echo "\n[8] Decisions on the page\n";
$put(['bad' => [$people['90030']], 'badcode' => 422, 'posts' => []]);
$punch(['90030']);
$cycle();
$key = $lab->one("SELECT event_key FROM adms.zenhr_attendance_outbox WHERE delivery_state='failed'");
$p = json_decode($run('$p = app(App\Services\ZenHrDeliveryStatus::class)->problems(); echo json_encode([count($p), $p[0]->badge, $p[0]->name, $p[0]->reason, $p[0]->state]);'), true);
$lab->check('the refused punch is listed with name and reason', $p[1] === '90030' && $p[2] === 'Synthetic 30' && $p[4] === 'failed' && str_contains($p[3], 'Refused by ZenHR (422): Validation failed'), $p);
$do = fn (string $a, string $rest) => (int) $run('echo app(App\Services\ZenHrDeliveryStatus::class)->decide("'.$a.'", '.$rest.', 1);');
$put(['bad' => []]);
$lab->check('send again: goes alone at the next cycle', $do('send', '["'.$key.'"], null') === 1 && $cycle() !== '' && $balance() === $even);
$lab->check('hold and release the punches of a number', $do('hold', '[], "36466"') === 1 && $state("badge_number='36466'") === ['needs_review' => 1] && $do('release', '[], "36466"') === 1 && $state("badge_number='36466'") === ['pending' => 1]);
$lab->check('delivered punches cannot be changed from the page', $do('send', '[], "90001"') + $do('hold', '[], "90001"') + $do('recorded', '[], "90001"') === 0);
$punch(['90001'], 'Overtime-Out');
$cycle();
$o = json_decode($run('$o = app(App\Services\ZenHrDeliveryStatus::class); echo json_encode([$o->otherTypes(), $o->overview()["queue"]]);'), true);
$lab->check('overtime punches wait visibly and are not sent as in or out', $o[0][0]['punches'] == 1 && $o[1] === 0 && $balance() === $even, $o);

echo "\n[9] Pages\n";
$lab->sql("ALTER TABLE dbo.Employee ADD DepartmentId int NULL");
$put(['bad' => [$people['90031']], 'badcode' => 422]);
$punch(['90031']);
$cycle();
$key = $lab->one("SELECT event_key FROM adms.zenhr_attendance_outbox WHERE delivery_state='failed'");
$lab->sql("UPDATE adms.zenhr_attendance_cursors SET updated_at=SYSUTCDATETIME(); UPDATE adms.devices SET last_seen=DATEADD(minute, CASE WHEN serial_number='LABBRANCH3' THEN -90 ELSE 0 END, SYSUTCDATETIME()), status='active'");
$web = <<<'PHP'
$u = App\Models\User::query()->firstOrCreate(["email" => "a@example.test"], ["name" => "Lab admin", "password" => "x", "role" => "admin", "is_active" => true]);
config(["session.driver" => "file"]);
app()->bind(App\Services\ZenHrOAuthService::class, fn () => new App\Services\ZenHrOAuthService);
$jar = []; $token = "";
$go = function (string $path, string $method = "GET", array $data = [], array $head = [], bool $in = true) use ($u, &$jar, &$token) {
    app()->forgetInstance("session.store"); Auth::forgetGuards(); if ($in) Auth::guard()->setUser($u);
    $r = Illuminate\Http\Request::create("https://at2.superfix.ae".$path, $method, $data, $jar); foreach ($head as $k => $v) $r->headers->set($k, $v);
    $x = app()->make(Illuminate\Contracts\Http\Kernel::class)->handle($r);
    foreach ($x->headers->getCookies() as $c) $jar[$c->getName()] = $c->getValue();
    if (preg_match("/name=\"_token\" value=\"([^\"]+)/", (string) $x->getContent(), $m)) $token = $m[1];
    return $x;
};
$text = fn ($x) => preg_replace("/\s+/", " ", html_entity_decode(strip_tags((string) $x->getContent())));
PHP;
$page = json_decode((string) preg_replace('/^.*RESULT/s', '', $run($web.<<<'PHP'
$d = $go("/admin/dashboard"); $live = $go("/admin/dashboard", "GET", [], ["X-Dashboard" => "1"]); $z = $go("/admin/integrations/zenhr");
$links = []; $walk = function ($n) use (&$walk, &$links) { isset($n["children"]) ? array_map($walk, $n["children"]) : $links[] = $n["route"]; };
app()->instance("request", Illuminate\Http\Request::create("https://at2.superfix.ae/admin/dashboard")); array_map($walk, App\Support\AdminMenu::groups()); array_push($links, ...array_column(App\Support\AdminMenu::shortcuts(), "route"));
$bad = []; foreach (array_unique($links) as $l) { try { app("router")->getRoutes()->match(Illuminate\Http\Request::create($l)); } catch (Throwable $e) { $bad[] = $l; } }
echo "RESULT".json_encode([$d->getStatusCode(), $text($d), str_contains($live->getContent(), "<html"), str_contains($text($live), "Terminals online"), $z->getStatusCode(), $text($z), count(array_unique($links)), $bad, $go("/admin/dashboard", "GET", [], [], false)->getStatusCode()]);
PHP)), true);
$lab->check('dashboard: offline terminal, refused punch and missing number are named', $page[0] === 200 && str_contains($page[1], '1 terminal offline') && str_contains($page[1], '1 punch refused by ZenHR') && str_contains($page[1], '1 employee number missing in ZenHR36466') && str_contains($page[1], '18 / 19'), $page[0]);
$lab->check('it refreshes without the frame, and only for people who are signed in', $page[2] === false && $page[3] && $page[8] === 302, [$page[2], $page[3], $page[8]]);
$lab->check('every link of the menu and every shortcut leads somewhere', $page[6] >= 43 && $page[7] === [], [$page[6], $page[7]]);
$lab->check('ZenHR page: reason and next attempt', $page[4] === 200 && str_contains($page[5], 'Refused by ZenHR (422): Validation failed') && str_contains($page[5], 'Synthetic 31'));
$post = fn (string $data, string $token = '$token') => $run($web.'$go("/admin/integrations/zenhr"); $x = $go("/admin/integrations/zenhr/decide", "POST", ["_token" => '.$token.'] + '.$data.'); echo $x->getStatusCode();');
$post('["action" => "send", "keys" => ["'.$key.'"]]');
$lab->check('without the tick nothing changes', $state("event_key='$key'") === ['failed' => 1]);
$post('["action" => "send", "confirm" => 1, "badge" => "90031"]');
$lab->check('a whole number can only be held, not sent or marked', $state("event_key='$key'") === ['failed' => 1]);
$post('["action" => "recorded", "confirm" => 1, "keys" => ["'.$key.'"]]');
$lab->check('"Already in ZenHR" settles the chosen punch', $state("event_key='$key'") === ['sent' => 1]);
$post('["action" => "hold", "confirm" => 1, "badge" => "36466"]');
$lab->check('"Do not send" stops the waiting for a number', $state("badge_number='36466'") === ['needs_review' => 1]);

echo "\n{$lab->checks} checks, ".count($lab->failures)." failed\n";
foreach ($lab->failures as $x) {
    echo "  - $x\n";
}
$c->destroy();
exec('rm -rf '.escapeshellarg($lab->dir));
exit($lab->failures ? 1 : 0);
