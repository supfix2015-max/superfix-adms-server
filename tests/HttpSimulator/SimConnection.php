<?php

namespace Tests\HttpSimulator;

use Illuminate\Database\SqlServerConnection;
use PDO;

/**
 * Stand-in for Att2000_V4 used only by the local HTTP simulator.
 *
 * Laravel's own SQL Server grammar writes every statement, exactly as in production.
 * The text is logged for check-tsql.py, then translated so that SQLite can run it.
 * Values come back as strings and timestamps lose fractions, as with pdo_sqlsrv and
 * datetime2(0). It is still NOT a SQL Server: real locking, deadlocks, collation,
 * plan choice and the driver itself are not reproduced.
 */
final class SimConnection extends SqlServerConnection
{
    private const HASH = "CONVERT(varchar(64), HASHBYTES('SHA2_256', CONVERT(varchar(max), template_data)), 2)";
    private static array $logged = [];

    public static function open(string $dir, string $name): self
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
        $pdo->exec('PRAGMA busy_timeout=15000');
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($dir.'/adms.sqlite').' AS adms');
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($dir.'/dbo.sqlite').' AS dbo');
        self::functions($pdo);
        $tables = $pdo->query("SELECT lower('adms.'||name) FROM adms.sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->sqliteCreateFunction('OBJECT_ID', static fn ($n, $t = null) => in_array(strtolower($n), $tables, true) ? 1 : null, -1);

        return new self($pdo, 'Att2000_V4', '', ['name' => $name, 'driver' => 'sqlsrv', 'log' => $dir.'/tsql.log']);
    }

    /** Unattached connection used only to create the operational tables from the real migrations. */
    public static function migrator(string $dir): \Illuminate\Database\SQLiteConnection
    {
        $pdo = new PDO('sqlite:'.$dir.'/adms.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return new class($pdo, 'main', '', ['name' => 'plain', 'driver' => 'sqlite']) extends \Illuminate\Database\SQLiteConnection
        {
            protected function run($query, $bindings, \Closure $callback)
            {
                $query = str_replace([' ON [adms].', 'GETDATE()'], [' ON ', 'CURRENT_TIMESTAMP'], $query);
                // Catalogue lookups in the migrations only ask "does it exist yet?"; the file is always new.
                if (str_contains($query, ' FROM sys.')) {
                    [$query, $bindings] = ['SELECT 0 AS total', []];
                }

                return parent::run($query, $bindings, $callback);
            }
        };
    }

    private static function functions(PDO $pdo): void
    {
        $pdo->sqliteCreateFunction('SIM_HASH', static fn ($v) => $v === null ? null : strtoupper(hash('sha256', (string) $v)), 1);
        $pdo->sqliteCreateFunction('DATALENGTH', static fn ($v) => $v === null ? null : 2 * strlen((string) $v), 1);
        $pdo->sqliteCreateFunction('year', static fn ($d) => (int) substr((string) $d, 0, 4));
        $pdo->sqliteCreateFunction('month', static fn ($d) => (int) substr((string) $d, 5, 2));
        $pdo->sqliteCreateFunction('json_value', static function ($json, $path) {
            $v = json_decode((string) $json, true);
            preg_match_all('/"([^"]+)"/', (string) $path, $m);
            foreach ($m[1] as $k) {
                $v = is_array($v) ? ($v[$k] ?? null) : null;
            }

            return is_scalar($v) ? (string) $v : null;
        }, 2);
    }

    protected function run($query, $bindings, \Closure $callback)
    {
        $log = $this->getConfig('log');
        if ($log && ! isset(self::$logged[$query])) {
            self::$logged[$query] = true;
            file_put_contents($log, json_encode([$this->getName(), $query, count($bindings)])."\n", FILE_APPEND | LOCK_EX);
        }

        if (str_starts_with($query, 'SET LOCK_TIMEOUT ')) {
            return true; // SQLite has no row locks; concurrency.php tests this
        }

        return parent::run(self::translate($query), $bindings, $callback);
    }

    public function prepareBindings(array $bindings)
    {
        // datetime2(0): no fractions survive the round trip.
        return array_map(static fn ($v) => is_string($v) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/D', $v) ? substr($v, 0, 19) : $v, parent::prepareBindings($bindings));
    }

    private static function translate(string $q): string
    {
        $q = str_replace([self::HASH, 'COUNT_BIG(', 'count_big('], ['SIM_HASH(template_data)', 'COUNT(', 'count('], $q);
        $q = preg_replace(["/\\bN'/", '/ with\((?:rowlock|updlock|holdlock|nolock|,)+\)/i'], ["'", ''], $q);
        if (preg_match('/^merge (\[.+?\]) using \(values (.+)\) \[laravel_source\] \((.+?)\) on (.+?) when matched then update set (.+?) when not matched/s', $q, $m)) {
            preg_match_all('/\[laravel_source\]\.(\[\w+\])/', $m[4], $on);
            $set = preg_replace('/\[laravel_source\]\./', 'excluded.', $m[5]);

            return "insert into {$m[1]} ({$m[3]}) values {$m[2]} on conflict(".implode(',', $on[1]).") do update set $set";
        }
        if (preg_match('/^select (distinct )?top (\d+) (.*)$/is', $q, $m)) {
            $q = 'select '.$m[1].$m[3].' limit '.$m[2];
        }
        if (stripos($q, 'update ') === 0) {
            $q = preg_replace('/\[\w+\]\.(\[\w+\] = )/', '$1', $q);
        }
        $q = preg_replace('/ offset (\d+) rows fetch next (\d+) rows only/i', ' limit $2 offset $1', $q);

        return preg_replace('/^(delete) top \(\d+\)/i', '$1', $q);
    }

    protected function createSavepoint()
    {
        $this->getPdo()->exec('SAVEPOINT trans'.($this->transactions + 1));
    }

    protected function performRollBack($toLevel)
    {
        $toLevel === 0 ? $this->getPdo()->rollBack() : $this->getPdo()->exec('ROLLBACK TO trans'.($toLevel + 1));
    }

    /** One writer at a time: the closest SQLite equivalent of the row locks used in production. */
    protected function createTransaction()
    {
        $outer = $this->transactions === 0;
        parent::createTransaction();
        if ($outer) {
            $this->getPdo()->exec('UPDATE adms.sim_lock SET n=n+1');
        }
    }
}
