<?php

/**
 * One separate process, started by concurrency.php so that several operators or terminals act at
 * the same instant with their own database connections. Usage: worker.php <start time> <json call>
 */

use App\Services\FingerprintHttpDelivery;
use App\Services\FingerprintReviewService;
use Tests\HttpSimulator\SimTerminal;

require __DIR__.'/load.php';
$app = require __DIR__.'/boot.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[, $start, $json] = $argv;
$call = json_decode($json, true);
$wait = static function () use ($start): void {
    while (microtime(true) < (float) $start) {
        usleep(500);
    }
};
try {
    if ($call['do'] === 'load') {
        // Steady traffic of one terminal: a punch and a heartbeat per round, resent until accepted.
        $t = new SimTerminal($call['serial'], $call['port'], $call['ip'], '2.4.0');
        foreach ($call['users'] as $pin => $u) {
            $t->user((string) $pin, $u['name'], $u['pri']);
        }
        $t->prints = $call['prints'];
        $wait();
        [$n, $retried, $slow] = [0, 0, 0.0];
        $end = microtime(true) + $call['seconds'];
        while (microtime(true) < $end) {
            $n++;
            $time = date('Y-m-d H:i:s', $call['base'] + $n);
            for ($try = 0; $try < 60; $try++) {
                $at = microtime(true);
                $r = $t->punch($call['pin'], $time);
                $slow = max($slow, microtime(true) - $at);
                if ($r['status'] === 200) {
                    break;
                }
                $retried++;
                usleep(500000);
            }
            if ($call['poll']) {
                $t->http('GET', $t->pollRequest()[1]);
            }
            usleep($call['pause'] * 1000);
        }
        echo json_encode(['ok' => true, 'punches' => $n, 'retried' => $retried, 'slowest_ms' => (int) ($slow * 1000)]);
        exit;
    }
    $wait();
    $result = match ($call['do']) {
        'approve', 'reject' => app(FingerprintReviewService::class)->decide($call['id'], $call['hash'], $call['do'], $call['targets'], $call['user'], $call['actor']),
        'retry' => app(FingerprintHttpDelivery::class)->retry($call['id'], $call['actor']) ?? 1,
        'office' => app(FingerprintHttpDelivery::class)->queueOffice($call['id'], $call['pin'], $call['actor']),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (Illuminate\Validation\ValidationException $e) {
    echo json_encode(['ok' => false, 'refused' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => substr($e->getMessage(), 0, 200)]);
}
