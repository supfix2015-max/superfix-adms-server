<?php

namespace Tests\HttpSimulator;

use Illuminate\Database\SqlServerConnection;
use PDO;
use RuntimeException;

/**
 * Runs the simulator against a real, disposable SQL Server instead of SQLite.
 *
 *   ADMS_SIM_SQLSRV=127.0.0.1,14333  ADMS_SIM_SQLSRV_SA_PASSWORD_FILE=/path  php tests/HttpSimulator/run.php
 *
 * The schema comes from the repository's own migrations and DBA scripts, and the
 * application signs in as the restricted adms_v2_app login, never as sa.
 * Only the dbo tables are approximations: their definition is not in this repository.
 *
 * Refuses any host that is not this machine, and any existing Att2000_V4 that this
 * class did not create itself.
 */
final class SqlServer
{
    public const DB = 'Att2000_V4';
    private const MARK = 'adms_simulator';
    private static array $login = [];

    public static function on(): bool
    {
        return (string) getenv('ADMS_SIM_SQLSRV') !== '';
    }

    /** @return array{string,string} */
    public static function address(): array
    {
        [$host, $port] = explode(',', (string) getenv('ADMS_SIM_SQLSRV')) + [1 => '1433'];
        if (! in_array($host, ['127.0.0.1', 'localhost'], true) || ! ctype_digit($port)) {
            throw new RuntimeException('The simulator only uses a SQL Server on this machine.');
        }

        return [$host, $port];
    }

    private static function secret(): string
    {
        $file = (string) getenv('ADMS_SIM_SQLSRV_SA_PASSWORD_FILE');

        return $file !== '' ? trim((string) file_get_contents($file)) : (string) getenv('ADMS_SIM_SQLSRV_SA_PASSWORD');
    }

    public static function pdo(string $user = 'sa', ?string $password = null, string $database = self::DB): PDO
    {
        [$host, $port] = self::address();

        return new PDO("sqlsrv:Server=$host,$port;Database=$database;Encrypt=yes;TrustServerCertificate=true;LoginTimeout=20", $user, $password ?? self::secret(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
    }

    /** Administrator connection for inspection, fault injection and the clock. Never handed to the application. */
    public static function admin(): SqlServerConnection
    {
        $c = new SqlServerConnection(fn () => self::pdo(), self::DB, '', ['name' => 'inspect', 'driver' => 'sqlsrv']);
        $c->setReconnector(fn ($c) => $c->setPdo(self::pdo()));

        return $c;
    }

    /** The restricted login of the application, for permission checks. */
    public static function restricted(): PDO
    {
        return self::pdo('adms_v2_app', self::$login['adms_v2_app']);
    }

    /** Settings for the application under test: the same names, driver options and logins as production uses. */
    public static function env(): array
    {
        if (! self::on()) {
            return [];
        }
        [$host, $port] = self::address();
        $port = getenv('ADMS_SIM_SQLSRV_APP_PORT') ?: $port;
        $encrypt = getenv('ADMS_SIM_SQLSRV_APP_PORT') ? 'no' : 'yes'; // the fault proxy has to read packet types
        $env = ['ADMS_SQLSRV_HOST' => $host, 'ADMS_SQLSRV_PORT' => $port, 'ADMS_SQLSRV_USERNAME' => 'adms_v2_app',
            'ADMS_SQLSRV_PASSWORD' => self::$login['adms_v2_app'] ?? '', 'ADMS_SQLSRV_ENCRYPT' => $encrypt, 'ADMS_SQLSRV_TRUST_SERVER_CERTIFICATE' => 'true',
            'LEGACY_SQLSRV_HOST' => $host, 'LEGACY_SQLSRV_PORT' => $port, 'LEGACY_SQLSRV_USERNAME' => 'sim_legacy_reader',
            'LEGACY_SQLSRV_PASSWORD' => self::$login['sim_legacy_reader'] ?? '', 'LEGACY_SQLSRV_ENCRYPT' => $encrypt, 'LEGACY_SQLSRV_TRUST_SERVER_CERTIFICATE' => 'true',
            'LEGACY_SQLSRV_WRITE_USERNAME' => 'adms_attendance_writer', 'LEGACY_SQLSRV_WRITE_PASSWORD' => self::$login['adms_attendance_writer'] ?? '',
            'LEGACY_SQLSRV_WRITE_TRUST_SERVER_CERTIFICATE' => 'true'];

        return $env;
    }

    public static function provision(Harness $h): void
    {
        $master = self::pdo('sa', null, 'master');
        if ($master->query("SELECT DB_ID('".self::DB."') i")->fetch()->i !== null) {
            $own = $master->query('SELECT COUNT(*) n FROM ['.self::DB."].sys.extended_properties WHERE class=0 AND name='".self::MARK."'")->fetch()->n;
            if ((int) $own !== 1) {
                throw new RuntimeException('Refusing: an '.self::DB.' database exists that the simulator did not create.');
            }
            $master->exec('ALTER DATABASE ['.self::DB.'] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE ['.self::DB.']');
        }
        $master->exec('CREATE DATABASE ['.self::DB.']');
        $master->exec('ALTER DATABASE ['.self::DB.'] SET READ_COMMITTED_SNAPSHOT '.(getenv('ADMS_SIM_RCSI') ? 'ON' : 'OFF').' WITH ROLLBACK IMMEDIATE');
        foreach (['adms_v2_setup', 'adms_v2_app', 'sim_legacy_reader', 'adms_attendance_writer'] as $login) {
            self::$login[$login] = 'S1m-'.bin2hex(random_bytes(12));
            $master->exec("IF SUSER_ID('$login') IS NOT NULL DROP LOGIN [$login]; CREATE LOGIN [$login] WITH PASSWORD='".self::$login[$login]."', CHECK_POLICY=OFF, DEFAULT_DATABASE=[".self::DB.']');
        }
        $sa = self::pdo();
        self::batches($sa, "EXEC sys.sp_addextendedproperty @name=N'".self::MARK."', @value=N'disposable';
GO
-- Approximation of the historical tables, limited to the columns the application uses.
CREATE TABLE dbo.Device(Id int IDENTITY PRIMARY KEY, DeviceSerialNumber varchar(80) NOT NULL, DeviceName varchar(120) NULL);
CREATE TABLE dbo.Employee(Id int IDENTITY PRIMARY KEY, BadgeNumber varchar(24) NOT NULL, NAME varchar(40) NULL);
CREATE TABLE dbo.Attendance(Id int IDENTITY PRIMARY KEY, BadgeNumber varchar(24) NOT NULL, VerifyTime datetime NOT NULL, DeviceSerialNumber varchar(80) NULL,
    VerifyType varchar(20) NULL, Status varchar(20) NULL, InsertDate datetime NULL);
GO
CREATE USER sim_legacy_reader FOR LOGIN sim_legacy_reader; GRANT SELECT ON SCHEMA::dbo TO sim_legacy_reader;
CREATE USER adms_attendance_writer FOR LOGIN adms_attendance_writer; GRANT SELECT ON SCHEMA::dbo TO adms_attendance_writer;
GRANT INSERT ON dbo.Attendance TO adms_attendance_writer; GRANT INSERT ON dbo.Employee TO adms_attendance_writer;
");
        self::script($sa, 'database/sql/setup_att2000_adms_schema.sql');
        // Real migrations, run by the setup login exactly as the runbook describes.
        file_put_contents($h->dir.'/env.json', json_encode(['APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'ADMS_SQLSRV_USERNAME' => 'adms_v2_setup', 'ADMS_SQLSRV_PASSWORD' => self::$login['adms_v2_setup']] + self::env()));
        $kernel = $h->app()->make(\Illuminate\Contracts\Console\Kernel::class);
        if ($kernel->call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException($kernel->output());
        }
        foreach (['docs/sql/adms-devices-requires-license', 'docs/sql/adms-fingerprint-sync-reviews', 'docs/sql/adms-device-employee-registration',
            'docs/sql/adms-zenhr-attendance-outbox', 'docs/sql/adms-zenhr-oauth-storage', 'database/sql/employee_enrollments', 'database/sql/device_registry',
            'database/sql/fingerprint_identity_links', 'database/sql/fingerprint_inventory_reports', 'database/sql/fingerprint_baseline'] as $file) {
            self::script($sa, $file.'.sql');
        }
    }

    public static function password(string $user): string
    {
        return self::$login[$user];
    }

    /** Applies one more DBA script to the disposable database. */
    public static function apply(string $file): void
    {
        self::script(self::pdo(), $file);
    }

    private static function script(PDO $db, string $file): void
    {
        try {
            self::batches($db, (string) file_get_contents(__DIR__.'/../../'.$file));
        } catch (\PDOException $e) {
            throw new RuntimeException("$file: ".$e->getMessage());
        }
    }

    private static function batches(PDO $db, string $sql): void
    {
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') {
                $s = $db->prepare($batch, [PDO::SQLSRV_ATTR_DIRECT_QUERY => true]);
                $s->execute();
                while ($s->nextRowset()) {
                    // Errors in later statements of a batch only surface here.
                }
            }
        }
    }
}
