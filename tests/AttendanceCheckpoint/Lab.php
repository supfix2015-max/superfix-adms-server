<?php

namespace Tests\AttendanceCheckpoint;

use PDO;
use RuntimeException;

/**
 * A disposable Att2000_V4 on a SQL Server of this machine, and "containers" that run the real artisan
 * commands against it. A container owns its storage directory; deleting it is what a redeploy does.
 * Synthetic data only. Refuses other hosts and any Att2000_V4 it did not create.
 */
final class Lab
{
    public const DB = 'Att2000_V4';
    private const MARK = 'attendance_checkpoint_lab';
    public const BRANCHES = 18;
    public const HILI = 'CEG9223661162';
    public const OFFICE = 'BZD5261200843';

    public PDO $db;
    public string $root;
    public string $dir;
    public int $checks = 0;
    public array $failures = [];
    private string $host;
    private string $port;
    private string $sa;
    private array $login = [];
    private int $containers = 0;

    public function __construct()
    {
        [$this->host, $this->port] = explode(',', (string) getenv('CHECKPOINT_SQLSRV')) + [1 => '1433'];
        if (! in_array($this->host, ['127.0.0.1', 'localhost'], true) || ! ctype_digit($this->port)) {
            throw new RuntimeException('Set CHECKPOINT_SQLSRV to a disposable SQL Server on this machine, such as 127.0.0.1,14335.');
        }
        $this->sa = trim((string) file_get_contents((string) getenv('CHECKPOINT_SA_PASSWORD_FILE')));
        $this->root = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir().'/checkpoint-lab-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    public function pdo(string $user = 'sa', ?string $password = null, string $database = self::DB): PDO
    {
        return new PDO("sqlsrv:Server=$this->host,$this->port;Database=$database;Encrypt=yes;TrustServerCertificate=true;LoginTimeout=30",
            $user, $password ?? $this->login[$user] ?? $this->sa,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
    }

    /** For feeder.php, which plays reception and also writes the lab's own list of expected rows. @return array{string,string,string} */
    public function credentials(): array
    {
        return ["sqlsrv:Server=$this->host,$this->port;Database=".self::DB.';Encrypt=yes;TrustServerCertificate=true', 'sa', $this->sa];
    }

    /** Runs a script batch by batch, reading every result so that late errors surface. */
    public function sql(string $sql, ?PDO $db = null): void
    {
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') {
                $s = ($db ?? $this->db)->prepare($batch, [PDO::SQLSRV_ATTR_DIRECT_QUERY => true]);
                $s->execute();
                while ($s->nextRowset()) {
                }
            }
        }
    }

    public function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    public function script(string $file): void
    {
        $this->sql((string) file_get_contents($this->root.'/'.$file));
    }

    public function provision(bool $rcsi, bool $checkpoint = true): void
    {
        $master = $this->pdo('sa', $this->sa, 'master');
        if ($master->query("SELECT DB_ID('".self::DB."')")->fetchColumn() !== null) {
            if ((int) $master->query('SELECT COUNT(*) FROM ['.self::DB."].sys.extended_properties WHERE class=0 AND name='".self::MARK."'")->fetchColumn() !== 1) {
                throw new RuntimeException('Refusing: this Att2000_V4 was not created by the lab.');
            }
            unset($this->db);
            $this->sql('ALTER DATABASE ['.self::DB.'] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE ['.self::DB.']', $master);
        }
        $this->sql('CREATE DATABASE ['.self::DB.'];
            ALTER DATABASE ['.self::DB.'] SET RECOVERY SIMPLE;
            ALTER DATABASE ['.self::DB.'] SET READ_COMMITTED_SNAPSHOT '.($rcsi ? 'ON' : 'OFF').' WITH ROLLBACK IMMEDIATE', $master);
        foreach (['adms_v2_setup', 'adms_v2_app', 'lab_reader', 'adms_attendance_writer'] as $l) {
            $this->login[$l] = 'L4b-'.bin2hex(random_bytes(12));
            $this->sql("IF SUSER_ID('$l') IS NOT NULL DROP LOGIN [$l]; CREATE LOGIN [$l] WITH PASSWORD='{$this->login[$l]}', CHECK_POLICY=OFF, DEFAULT_DATABASE=[".self::DB.']', $master);
        }
        $this->db = $this->pdo();
        $this->sql("EXEC sys.sp_addextendedproperty @name=N'".self::MARK."', @value=N'disposable';
GO
-- Approximation of the historical tables, limited to the columns the application uses.
CREATE TABLE dbo.Device(Id int IDENTITY PRIMARY KEY, DeviceSerialNumber nvarchar(50) NOT NULL, DeviceAliasName nvarchar(50) NULL, DeviceName nvarchar(50) NULL);
CREATE TABLE dbo.Employee(Id int IDENTITY PRIMARY KEY, BadgeNumber nvarchar(24) NOT NULL, NAME nvarchar(40) NULL);
CREATE TABLE dbo.Attendance(Id int IDENTITY PRIMARY KEY, BadgeNumber nvarchar(24) NOT NULL, VerifyTime datetime NOT NULL, DeviceSerialNumber nvarchar(50) NULL,
    VerifyType nvarchar(20) NULL, StatusId int NULL, Status nvarchar(20) NULL, InsertDate datetime NULL, Remark nvarchar(50) NULL);
CREATE INDEX IX_lab_attendance ON dbo.Attendance(BadgeNumber, VerifyTime);
GO
CREATE USER lab_reader FOR LOGIN lab_reader; GRANT SELECT ON SCHEMA::dbo TO lab_reader;
CREATE USER adms_attendance_writer FOR LOGIN adms_attendance_writer; GRANT SELECT ON SCHEMA::dbo TO adms_attendance_writer; GRANT INSERT ON dbo.Attendance TO adms_attendance_writer; GRANT INSERT ON dbo.Employee TO adms_attendance_writer;
");
        $this->script('database/sql/setup_att2000_adms_schema.sql');
        [$code, $out] = $this->container()->artisan(['migrate', '--force'], ['ADMS_SQLSRV_USERNAME' => 'adms_v2_setup', 'ADMS_SQLSRV_PASSWORD' => $this->login['adms_v2_setup']]);
        if ($code !== 0) {
            throw new RuntimeException($out);
        }
        $this->script('docs/sql/adms-devices-requires-license.sql');
        $this->script('docs/sql/adms-zenhr-attendance-outbox.sql');
        $this->script('docs/sql/adms-device-employee-registration.sql');
        if ($checkpoint) {
            $this->script('docs/sql/adms-attendance-checkpoint.sql');
        }
        $this->sql("CREATE SCHEMA lab;
GO
CREATE TABLE lab.expected(staged_id bigint PRIMARY KEY, cls varchar(16) NOT NULL);
            GRANT SELECT, INSERT ON lab.expected TO adms_v2_app;
            INSERT dbo.Employee(BadgeNumber, NAME) SELECT CAST(90000+value AS nvarchar(24)), CONCAT('Synthetic ', value) FROM GENERATE_SERIES(0,399);
            INSERT dbo.Device(DeviceSerialNumber, DeviceName) SELECT CASE value WHEN 0 THEN '".self::HILI."' ELSE CONCAT('LABBRANCH', value) END, CONCAT('Lab ', value) FROM GENERATE_SERIES(0,17);
            INSERT adms.devices(sn, serial_number, name, created_at, updated_at) SELECT DeviceSerialNumber, DeviceSerialNumber, DeviceName, SYSUTCDATETIME(), SYSUTCDATETIME() FROM dbo.Device ORDER BY Id;
            INSERT adms.devices(sn, serial_number, name, created_at, updated_at) VALUES('".self::OFFICE."', '".self::OFFICE."', 'Lab office', SYSUTCDATETIME(), SYSUTCDATETIME());");
    }

    /**
     * Staged punches of every kind the promoter distinguishes, in the shape reception stores them.
     * The kind of each row is written to lab.expected, which only the checks read.
     */
    public function stage(int $count): void
    {
        $first = (int) $this->one("SELECT COALESCE(MAX(id),0)+1 FROM adms.attendance_logs");
        $office = (int) $this->one("SELECT id FROM adms.devices WHERE serial_number='".self::OFFICE."'");
        $dev = (int) $this->one('SELECT MIN(id) FROM adms.devices');
        $this->sql("SET NOCOUNT ON;
            DROP TABLE IF EXISTS #n, #r;
            SELECT value AS n, value % 500 AS k INTO #n FROM GENERATE_SERIES($first, ".($first + $count - 1).");
            SELECT n, k, CASE k WHEN 1 THEN 'unknown' WHEN 2 THEN 'future' WHEN 3 THEN 'before' WHEN 4 THEN 'hili' WHEN 5 THEN 'office' WHEN 6 THEN 'nobadge'
                    WHEN 7 THEN 'ambiguous' WHEN 8 THEN 'noverify' WHEN 11 THEN 'repeat' WHEN 13 THEN 'conflict' WHEN 14 THEN 'deleted' WHEN 15 THEN 'present' WHEN 17 THEN 'nodevice' ELSE 'ok' END AS cls,
                -- 11 repeats the punch of 10; 13 contradicts the punch of 12
                CASE WHEN k IN (11,13) THEN n-1 ELSE n END AS b INTO #r FROM #n;
            SET IDENTITY_INSERT adms.attendance_logs ON;
            INSERT adms.attendance_logs(id, device_id, employee_code, log_type, punch_state, verify_type, log_time, payload_hash, raw_payload, status, source, created_at, updated_at, deleted_at)
            SELECT n, CASE cls WHEN 'office' THEN $office WHEN 'nodevice' THEN NULL WHEN 'hili' THEN $dev ELSE $dev + b % 18 END,
                CASE cls WHEN 'unknown' THEN CONCAT('7', 1000 + n % 7) WHEN 'nobadge' THEN '' ELSE CAST(90000 + (b * 7919) % 400 AS varchar(24)) END,
                CASE WHEN cls='ambiguous' THEN 'unknown' WHEN n % 2 = 0 THEN 'checkin' ELSE 'checkout' END, 'x',
                CASE cls WHEN 'noverify' THEN 'unknown' ELSE 'fingerprint' END,
                -- stored in UTC, four hours behind the device
                CASE cls WHEN 'future' THEN DATEADD(minute, n % 1000, '2030-01-01') WHEN 'before' THEN DATEADD(second, n % 80000, '2026-10-01') WHEN 'hili' THEN DATEADD(second, n % 80000, '2026-11-05')
                    ELSE DATEADD(second, (b % 200000) * 15, '2026-11-13') END,
                LOWER(CONVERT(char(64), HASHBYTES('SHA2_256', CONCAT('lab', n)), 2)),
                CASE cls WHEN 'ambiguous' THEN '{\"Status\":\"9\",\"Verify\":\"1\"}' WHEN 'noverify' THEN '{\"Status\":\"0\",\"Verify\":\"\"}'
                    WHEN 'repeat' THEN CONCAT('{\"Status\":\"', b % 2, '\",\"Verify\":\"1\",\"Again\":1}') ELSE CONCAT('{\"Status\":\"', n % 2, '\",\"Verify\":\"1\"}') END,
                'processed', 'adms', SYSUTCDATETIME(), SYSUTCDATETIME(), CASE cls WHEN 'deleted' THEN SYSUTCDATETIME() END
            FROM #r ORDER BY n;
            SET IDENTITY_INSERT adms.attendance_logs OFF;
            INSERT lab.expected SELECT n, cls FROM #r;
            INSERT dbo.Attendance(BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status, InsertDate, Remark)
            SELECT l.employee_code, DATEADD(hour, 4, l.log_time), d.serial_number, 'FingerPrint', CASE WHEN l.id % 2 = 0 THEN 'Check-In' ELSE 'Check-Out' END, SYSUTCDATETIME(), 'earlier system'
            FROM adms.attendance_logs l JOIN lab.expected e ON e.staged_id=l.id AND e.cls='present' JOIN adms.devices d ON d.id=l.device_id WHERE l.id >= $first;");
    }

    /** Older punches of the original table, unrelated to the staged ones. */
    public function history(int $count): void
    {
        $this->sql("INSERT dbo.Attendance(BadgeNumber, VerifyTime, DeviceSerialNumber, VerifyType, Status, InsertDate, Remark)
            SELECT CAST(90000 + value % 400 AS nvarchar(24)), DATEADD(second, value * 37, '2024-01-01'), 'LABOLD', 'FingerPrint', 'Check-In', '2024-01-01', 'history' FROM GENERATE_SERIES(1, $count)");
    }

    /** What dbo.Attendance must contain, worked out in T-SQL and independent of the application code. */
    private const WANTED = "SELECT DISTINCT CAST(l.employee_code AS nvarchar(24)) b, CAST(DATEADD(hour,4,l.log_time) AS datetime) t, CAST(d.serial_number AS nvarchar(50)) s,
            CAST(CASE JSON_VALUE(l.raw_payload,'$.Status') WHEN '0' THEN 'Check-In' ELSE 'Check-Out' END AS nvarchar(20)) st
        FROM adms.attendance_logs l JOIN lab.expected e ON e.staged_id=l.id JOIN adms.devices d ON d.id=l.device_id
        WHERE e.cls IN ('ok','repeat','present')";
    private const STORED = "SELECT BadgeNumber b, VerifyTime t, DeviceSerialNumber s, Status st FROM dbo.Attendance WHERE COALESCE(Remark,'') <> 'history'";

    /** @return array{lost:int,extra:int,duplicate:int,wanted:int} */
    public function compare(): array
    {
        return array_map('intval', [
            'lost' => $this->one('SELECT COUNT(*) FROM ('.self::WANTED.' EXCEPT '.self::STORED.') x'),
            'extra' => $this->one('SELECT COUNT(*) FROM ('.self::STORED.' EXCEPT '.self::WANTED.') x'),
            'duplicate' => $this->one('SELECT COALESCE(SUM(c-1),0) FROM (SELECT COUNT(*) c FROM ('.self::STORED.') s GROUP BY b,t,s,st HAVING COUNT(*)>1) x'),
            'wanted' => $this->one('SELECT COUNT(*) FROM ('.self::WANTED.') x'),
        ]);
    }

    public function container(?string $root = null): Container
    {
        $dir = $this->dir.'/c'.++$this->containers;
        foreach (['app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $d) {
            mkdir($dir.'/'.$d, 0700, true);
        }

        return new Container($root ?? $this->root, $dir, $this->env() + ['LARAVEL_STORAGE_PATH' => $dir]);
    }

    private function env(): array
    {
        $server = ['HOST' => $this->host, 'PORT' => $this->port, 'DATABASE' => self::DB, 'ENCRYPT' => 'yes', 'TRUST_SERVER_CERTIFICATE' => 'true'];
        $env = ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'APP_URL' => 'https://at2.superfix.ae', 'LOG_CHANNEL' => 'single', 'DB_CONNECTION' => 'sqlsrv', 'CACHE_DRIVER' => 'file', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
            'ADMS_INSTANCE_ROLE' => 'dual', 'ADMS_SQLSRV_SCHEMA' => 'adms', 'ADMS_SQLSRV_USERNAME' => 'adms_v2_app', 'ADMS_SQLSRV_PASSWORD' => $this->login['adms_v2_app'],
            'LEGACY_SQLSRV_USERNAME' => 'lab_reader', 'LEGACY_SQLSRV_PASSWORD' => $this->login['lab_reader'],
            'LEGACY_SQLSRV_WRITE_USERNAME' => 'adms_attendance_writer', 'LEGACY_SQLSRV_WRITE_PASSWORD' => $this->login['adms_attendance_writer'], 'LEGACY_SQLSRV_WRITE_TRUST_SERVER_CERTIFICATE' => 'true',
            'LEGACY_SQLSRV_ATTENDANCE_WRITE_ENABLED' => 'true', 'LEGACY_SQLSRV_ATTENDANCE_PROMOTER_ENABLED' => 'true', 'LEGACY_SQLSRV_ATTENDANCE_TIMEZONE' => 'Asia/Dubai',
            // Collects into the local outbox table only. Sending stays off and no address is configured.
            'ZENHR_ENABLED' => 'true', 'ZENHR_ATTENDANCE_BRANCH_ID' => '17787', 'ZENHR_ATTENDANCE_TRANSACTION_ID' => '1', 'ZENHR_OUTBOX_CUTOFF_LOCAL' => '2026-12-20 00:00:00', 'ZENHR_ATTENDANCE_AUTO_SEND' => 'false', 'ZENHR_ATTENDANCE_POST_ENABLED' => 'false'];
        foreach ($server as $k => $v) {
            $env['ADMS_SQLSRV_'.$k] = $env['LEGACY_SQLSRV_'.$k] = $v;
        }

        return $env;
    }

    public function check(string $what, bool $ok, mixed $detail = null): void
    {
        $this->checks++;
        if (! $ok) {
            $this->failures[] = $what;
        }
        echo ($ok ? '  ok    ' : '  FAIL  ').$what.($detail === null ? '' : '  ['.(is_string($detail) ? $detail : json_encode($detail)).']')."\n";
    }

    public function complete(string $when): void
    {
        $r = $this->compare();
        $this->check("$when: nothing lost, nothing extra, nothing twice", $r['lost'] + $r['extra'] + $r['duplicate'] === 0, $r);
    }
}

final class Container
{
    private $worker = null;

    public function __construct(private string $root, public string $dir, private array $env)
    {
    }

    /** @return array{int,string,float} exit code, output, seconds */
    public function artisan(array $args, array $env = []): array
    {
        $start = microtime(true);
        $p = proc_open([PHP_BINARY, $this->root.'/artisan', ...$args], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->root, $env + $this->env);
        $out = stream_get_contents($pipes[1]);

        return [proc_close($p), $out, microtime(true) - $start];
    }

    /** @return array{int,string,float} */
    public function promote(string ...$args): array
    {
        return $this->artisan(['adms:attendance-promote', '--apply', '--limit=250', ...$args]);
    }

    /** The real worker script with its two fixed paths replaced and its pause shortened. */
    public function startWorker(int $pause = 1): void
    {
        $sh = (string) file_get_contents($this->root.'/docker/zenhr-outbox-worker.sh');
        $sh = str_replace(['/var/www/html', '/usr/local/bin/php'], [$this->root, PHP_BINARY], $sh);
        file_put_contents($this->dir.'/worker.sh', preg_replace('/^(\s*)sleep (\d+|"\$wait")$/m', '$1sleep '.$pause, $sh));
        $log = ['file', $this->dir.'/worker.log', 'a'];
        $this->worker = proc_open(['setsid', '/bin/sh', $this->dir.'/worker.sh'], [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->root, $this->env);
    }

    /** Power cut: the whole process group at once, whatever it is doing. */
    public function kill(): void
    {
        if ($this->worker) {
            $pid = proc_get_status($this->worker)['pid'];
            posix_kill(-$pid, SIGKILL);
            proc_close($this->worker);
            $this->worker = null;
        }
    }

    public function log(): string
    {
        return (string) @file_get_contents($this->dir.'/worker.log');
    }

    /** A redeploy: the container and its files are gone. */
    public function destroy(): void
    {
        $this->kill();
        exec('rm -rf '.escapeshellarg($this->dir));
    }
}
