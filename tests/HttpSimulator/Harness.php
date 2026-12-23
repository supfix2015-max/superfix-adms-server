<?php

namespace Tests\HttpSimulator;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Disposable databases, server process and assertions for run.php. Synthetic data only. */
final class Harness
{
    public string $dir;
    public int $port;
    public int $checks = 0;
    public array $failures = [];
    private $server = null;
    private $app = null;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/adms-sim-'.bin2hex(random_bytes(5));
        foreach (['', '/storage/app', '/storage/framework/cache/data', '/storage/framework/sessions', '/storage/framework/views', '/storage/logs'] as $d) {
            mkdir($this->dir.$d, 0700, true);
        }
        touch($this->dir.'/SIMULATOR');
        register_shutdown_function(fn () => $this->stop());
    }

    public static function template(int $seed): string
    {
        // Deterministic noise. Not derived from, and not matchable to, any finger.
        $bytes = 'SIM10';
        for ($i = 0; strlen($bytes) < 1200; $i++) {
            $bytes .= hash('sha256', "synthetic-$seed-$i", true);
        }

        return base64_encode(substr($bytes, 0, 1200));
    }

    /** @param array<string,string> $env */
    public function start(array $env): void
    {
        $this->halt();
        file_put_contents($this->dir.'/env.json', json_encode($env + SqlServer::env() + [
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'ADMS_PILOT_ENABLED' => 'true', 'ADMS_ALLOW_HISTORICAL_DEVICES' => 'true', 'ADMS_PILOT_SERIALS' => 'BZD5261200843',
            'ADMS_INSTANCE_ROLE' => 'dual', 'ZKTECO_REQUIRE_TOKEN' => 'false', 'ZKTECO_COMMAND_REQUIRE_TOKEN' => 'true',
            'ZKTECO_DISPATCH_COMMANDS' => 'false', 'ZKTECO_AUTO_REGISTER_DEVICES' => 'false', 'ZKTECO_REGISTRY_PROXIES' => '127.0.0.1',
        ]));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->server = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=1', '-S', '127.0.0.1:'.$this->port, __DIR__.'/router.php'],
            [['file', '/dev/null', 'r'], ['file', $this->dir.'/server.log', 'a'], ['file', $this->dir.'/server.log', 'a']],
            $pipes, null, ['ADMS_SIM_DIR' => $this->dir, 'PHP_CLI_SERVER_WORKERS' => getenv('ADMS_SIM_WORKERS') ?: '4', 'PATH' => getenv('PATH')]);
        for ($i = 0; $i < 60; $i++) {
            usleep(100000);
            if ($s = @fsockopen('127.0.0.1', $this->port)) {
                fclose($s);

                return;
            }
        }
        throw new \RuntimeException('Simulator server did not start: '.file_get_contents($this->dir.'/server.log'));
    }

    public function app()
    {
        if (! $this->app) {
            putenv('ADMS_SIM_DIR='.$this->dir);
            $this->app = require __DIR__.'/boot.php';
            $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        }

        return $this->app;
    }

    public function reload(): void
    {
        // Admin-side calls in this process must see the same settings as the server.
        $this->app = null;
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        $this->app();
    }

    public function provision(): void
    {
        if (SqlServer::on()) {
            SqlServer::provision($this);

            return;
        }
        (new \PDO('sqlite:'.$this->dir.'/dbo.sqlite'))->exec('CREATE TABLE Device(Id INTEGER PRIMARY KEY, DeviceSerialNumber TEXT, DeviceName TEXT);
            CREATE TABLE Employee(Id INTEGER PRIMARY KEY, BadgeNumber TEXT, NAME TEXT);
            CREATE TABLE Attendance(Id INTEGER PRIMARY KEY, BadgeNumber TEXT)');
        file_put_contents($this->dir.'/env.json', json_encode(['APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32))]));
        $app = $this->app();
        config(['database.connections.plain' => ['driver' => 'sqlite']]);
        DB::extend('plain', fn () => SimConnection::migrator($this->dir));
        $default = config('database.default');
        config(['database.default' => 'plain']);
        DB::setDefaultConnection('plain');
        $skip = ['2026_11_12_000002', '2026_11_19_000001', '2026_12_15_000001'];
        $paths = array_values(array_filter(glob(database_path('migrations').'/*.php'),
            fn ($p) => ! array_filter($skip, fn ($s) => str_contains($p, $s))));
        $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        if ($kernel->call('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true]) !== 0) {
            throw new \RuntimeException($kernel->output());
        }
        DB::setDefaultConnection($default);
        DB::purge('plain');
        // SQLite equivalents of the bundled DBA scripts (docs/sql, database/sql), constraints included.
        (new \PDO('sqlite:'.$this->dir.'/adms.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]))->exec("
            CREATE TABLE sim_lock(n INTEGER); INSERT INTO sim_lock VALUES(0);
            ALTER TABLE devices ADD COLUMN requires_license INTEGER DEFAULT 0;
            CREATE TABLE fingerprint_sync_reviews(id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id BETWEEN 1 AND 49999999),
              source_biometric_id INTEGER NOT NULL, version_hash TEXT NOT NULL, source_device_id INTEGER NOT NULL, target_device_id INTEGER NOT NULL,
              target_serial TEXT NOT NULL, employee_code TEXT NOT NULL, user_name TEXT NOT NULL, finger_slot INTEGER NOT NULL CHECK(finger_slot BETWEEN 0 AND 9),
              approved_by INTEGER NOT NULL, state TEXT NOT NULL CHECK(length(state)<=24 AND state IN ('rejected','pending_user','sent_user','pending_fp','sent_fp','done','already_present','failed','unknown','conflict','stale')),
              sent_at TEXT, last_result TEXT CHECK(last_result IS NULL OR length(last_result)<=80), created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
              UNIQUE(source_biometric_id,version_hash,target_device_id));
            CREATE TABLE employee_registration_requests(id INTEGER PRIMARY KEY, device_id INTEGER, employee_code TEXT, incoming_name TEXT, existing_name TEXT,
              state TEXT, verified_source INTEGER DEFAULT 0, reviewed_by INTEGER, created_at TEXT, updated_at TEXT, UNIQUE(device_id,employee_code,incoming_name));
            CREATE TABLE employee_enrollments(id INTEGER PRIMARY KEY, badge TEXT, employee_name TEXT, device_id INTEGER, serial TEXT, finger INTEGER, state TEXT,
              created_by INTEGER, created_epoch INTEGER, sent_epoch INTEGER, ack_code INTEGER, source_id INTEGER, version_hash TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE fingerprint_identity_links(source_biometric_id INTEGER, source_device_id INTEGER, source_code TEXT, finger_slot INTEGER, version_hash TEXT,
              directory_code TEXT, directory_name TEXT, reviewed_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE fingerprint_inventory_reports(id INTEGER PRIMARY KEY, archive_digest TEXT, captured_at INTEGER, encrypted_index TEXT, imported_at TEXT);
            CREATE TABLE device_registry(serial TEXT PRIMARY KEY, branch TEXT, model TEXT, state TEXT NOT NULL, attendance INTEGER, fingerprints INTEGER, preview INTEGER,
              enrollment INTEGER, sync_out INTEGER, last_ip TEXT, previous_ip TEXT, last_contact INTEGER, overlap_at INTEGER, revision INTEGER NOT NULL DEFAULT 0, changed_by INTEGER, changed_at TEXT);
            CREATE TABLE device_registry_events(id INTEGER PRIMARY KEY, serial TEXT NOT NULL, event_name TEXT NOT NULL, detail TEXT, actor INTEGER, recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        ");
    }

    /** Looks at the data from outside the application: administrator on SQL Server, a second handle on SQLite. */
    public function db(): Connection
    {
        return SqlServer::on() ? SqlServer::admin() : SimConnection::open($this->dir, 'inspect');
    }

    public function check(bool $ok, string $label): void
    {
        $this->checks++;
        if (! $ok) {
            $this->failures[] = $label;
        }
        echo($ok ? '  PASS  ' : '  FAIL  ').$label."\n";
    }

    private function halt(): void
    {
        if ($this->server) {
            $pid = proc_get_status($this->server)['pid'];
            // The built-in server forks workers; stop only that process family.
            foreach (explode("\n", trim((string) shell_exec('pgrep -P '.(int) $pid))) as $child) {
                if ($child !== '') {
                    posix_kill((int) $child, 15);
                }
            }
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    public function stop(): void
    {
        $this->halt();
        if (is_file($this->dir.'/SIMULATOR') && ! getenv('ADMS_SIM_KEEP')) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->dir);
        }
    }
}
