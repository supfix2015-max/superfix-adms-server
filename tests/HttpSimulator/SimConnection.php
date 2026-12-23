<?php

namespace Tests\HttpSimulator;

use Illuminate\Database\SQLiteConnection;
use PDO;

/**
 * SQLite stand-in for Att2000_V4, used only by the local HTTP simulator.
 *
 * It rewrites the handful of T-SQL expressions the ADMS services use. It is NOT
 * a SQL Server: locking hints, collation, datetime2 rounding and permissions
 * are not reproduced and still need a staging run on a real instance.
 */
final class SimConnection extends SQLiteConnection
{
    private const HASH = "CONVERT(varchar(64), HASHBYTES('SHA2_256', CONVERT(varchar(max), template_data)), 2)";

    public static function open(string $dir, string $name): self
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout=8000');
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($dir.'/adms.sqlite').' AS adms');
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($dir.'/dbo.sqlite').' AS dbo');
        $pdo->sqliteCreateFunction('SIM_HASH', static fn ($v) => $v === null ? null : strtoupper(hash('sha256', (string) $v)), 1);
        $pdo->sqliteCreateFunction('DATALENGTH', static fn ($v) => $v === null ? null : 2 * strlen((string) $v), 1);
        $tables = $pdo->query("SELECT lower('adms.'||name) FROM adms.sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->sqliteCreateFunction('OBJECT_ID', static fn ($n, $t = null) => in_array(strtolower($n), $tables, true) ? 1 : null, -1);

        return new self($pdo, 'sim', '', ['name' => $name, 'driver' => 'sqlite']);
    }

    /** Unattached connection used only to create the operational tables from the real migrations. */
    public static function migrator(string $dir): self
    {
        $pdo = new PDO('sqlite:'.$dir.'/adms.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return new self($pdo, 'main', '', ['name' => 'plain', 'driver' => 'sqlite', 'migrator' => true]);
    }

    protected function run($query, $bindings, \Closure $callback)
    {
        $query = str_replace([self::HASH, 'COUNT_BIG(', 'GETDATE()'], ['SIM_HASH(template_data)', 'COUNT(', 'CURRENT_TIMESTAMP'], $query);
        $query = preg_replace("/\\bN'/", "'", $query);

        if ($this->getConfig('migrator')) {
            $query = str_replace(' ON [adms].', ' ON ', $query);
            // Catalogue lookups in the migrations only ask "does it exist yet?"; the file is always new.
            if (str_contains($query, ' FROM sys.')) {
                $query = 'SELECT 0 AS total';
                $bindings = [];
            }
        }

        return parent::run($query, $bindings, $callback);
    }

    /** One writer at a time: the closest SQLite equivalent of the row locks used in production. */
    protected function createTransaction()
    {
        $outer = $this->transactions === 0;
        parent::createTransaction();
        if ($outer && ! $this->getConfig('migrator')) {
            $this->getPdo()->exec('UPDATE adms.sim_lock SET n=n+1');
        }
    }
}
