<?php

// Boots the real application against throw-away data. Shared by the
// HTTP router and the runner. Refuses to start without the simulator marker.

use Illuminate\Support\Facades\DB;
use Tests\HttpSimulator\SimConnection;

$simDir = getenv('ADMS_SIM_DIR');
if (! $simDir || ! is_file($simDir.'/SIMULATOR')) {
    fwrite(STDERR, "ADMS_SIM_DIR is not a simulator directory.\n");
    exit(1);
}
// Never inherit real credentials: the framework requires these names, nothing connects to them.
$simEnv = json_decode((string) @file_get_contents($simDir.'/env.json'), true) ?: [];
foreach ($simEnv + [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'LOG_CHANNEL' => 'single', 'APP_TIMEZONE' => 'Asia/Dubai',
    'DB_CONNECTION' => 'sqlsrv', 'ADMS_SQLSRV_HOST' => 'sim.invalid', 'LEGACY_SQLSRV_HOST' => 'sim.invalid',
    'ADMS_SQLSRV_DATABASE' => 'Att2000_V4', 'LEGACY_SQLSRV_DATABASE' => 'Att2000_V4', 'ADMS_SQLSRV_SCHEMA' => 'adms',
    'CACHE_DRIVER' => 'file', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$_ENV['LARAVEL_STORAGE_PATH'] = $_SERVER['LARAVEL_STORAGE_PATH'] = $simDir.'/storage';

require_once __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->booting(static function () use ($simDir, $simEnv): void {
    if (isset($simEnv['ADMS_SQLSRV_USERNAME'])) {
        return; // A disposable real SQL Server (SqlServer.php): Laravel's own driver, unmodified.
    }
    DB::extend('sqlsrv', static fn ($config, $name) => SimConnection::open($simDir, $name));
    DB::extend('legacy_sqlsrv', static fn ($config, $name) => SimConnection::open($simDir, $name));
    DB::extend('legacy_sqlsrv_writer', static fn () => throw new RuntimeException('Directory writes are disabled in the simulator.'));
});

return $app;
