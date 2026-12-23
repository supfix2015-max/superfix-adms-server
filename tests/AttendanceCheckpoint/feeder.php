<?php

// Stands in for reception while the promoter runs: transactions that overlap, commit out of order
// or roll back. Prints one line per committed row. Arguments: lab connection as JSON on stdin.
[$dsn, $user, $password, $worker, $seconds, $holdMs, $devices] = json_decode(stream_get_contents(STDIN), true);
$db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
mt_srand(1000 + $worker);
$insert = $db->prepare("SET NOCOUNT ON; INSERT adms.attendance_logs(device_id, employee_code, log_type, punch_state, verify_type, log_time, payload_hash, raw_payload, status, source, created_at, updated_at)
    VALUES(?, ?, 'checkin', 'x', 'fingerprint', DATEADD(second, CAST(? AS int), '2026-12-20'), ?, '{\"Status\":\"0\",\"Verify\":\"1\"}', 'processed', 'adms', SYSUTCDATETIME(), SYSUTCDATETIME()); SELECT CAST(SCOPE_IDENTITY() AS bigint)");
$until = microtime(true) + $seconds;
$n = $committed = $rolled = 0;
while (microtime(true) < $until) {
    $db->beginTransaction();
    $ids = [];
    for ($i = mt_rand(1, 4); $i > 0; $i--) {
        $n++;
        $insert->execute([$devices[mt_rand(1, 17)], (string) (90000 + mt_rand(0, 399)), $worker * 40000 + $n, hash('sha256', "feed-$worker-$n")]);
        $ids[] = $insert->fetchColumn();
        $insert->closeCursor();
    }
    usleep(mt_rand(0, $holdMs) * 1000);
    if (mt_rand(1, 10) === 1) {
        $db->rollBack();
        $rolled++;
    } else {
        $db->exec('INSERT lab.expected(staged_id, cls) VALUES'.implode(',', array_map(fn ($id) => "($id,'ok')", $ids)));
        $db->commit();
        $committed += count($ids);
    }
    usleep(mt_rand(0, 150) * 1000);
}
echo json_encode(['committed' => $committed, 'rolled_back_transactions' => $rolled]);
