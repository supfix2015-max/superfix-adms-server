<?php

namespace App\Console\Commands;

use App\Models\AttendanceLog;
use App\Models\Device;
use App\Services\AttendanceCheckpoint;
use App\Services\LegacyAttendanceValueMapper;
use App\Services\LegacyAttendanceWriter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Idempotently promotes accepted staged punches into the ORIGINAL attendance
 * ledger, without updating or deleting existing original rows.
 *
 * Operational safety:
 * - read-only by default; --apply AND explicit environment opt-in required.
 * - exactly the 18 branch terminals (excludes old/office records).
 * - unknown badges, ambiguous statuses, future dates, old Hili clocks are
 *   skipped for manual reconciliation.
 * - position kept in SQL Server (AttendanceCheckpoint): a restart, redeploy or new
 *   container continues where the last one stopped. Punches that may become valid later
 *   (such as a badge not yet in dbo.Employee) are listed beside it and tried again.
 *   Without its tables the command keeps the previous file cursor, lost with the container.
 * - INSERT is serialized/deduplicated by LegacyAttendanceWriter.
 */
final class PromoteStagedAttendanceCommand extends Command
{
    private const CACHE_KEY = 'adms:attendance-promoter:last-scanned-id';

    private const START = '2026-11-03 00:00:00';

    private const EXCLUDED = [
        'A555180560731', // Old Samha 2
        'A555174860487', // Old Khaleej
        'CEG9201260631', // Old North Yas
        'BZD5251200272', // Original replaced terminal
        'BZD5261200843', // Office test UA300
    ];

    protected $signature = 'adms:attendance-promote
        {--limit=250 : Number of staged rows to examine per invocation, max 1000}
        {--from-id= : Override saved cursor (for operator dry runs / reconciliations)}
        {--max-seconds=20 : Keep reading full batches for up to this long, max 300; needs the SQL Server checkpoint}
        {--apply : Insert verified missing rows into original dbo.Attendance}';

    protected $description = 'Reconcile ADMS staged punches into original dbo.Attendance (dry-run by default)';

    private array $stats = [
        'read' => 0, 'inserted' => 0, 'already_present' => 0,
        'candidate' => 0, 'review' => 0, 'excluded' => 0,
    ];

    public function handle(LegacyAttendanceWriter $writer, AttendanceCheckpoint $checkpoint): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Limit must be between 1 and 1000.');
            return self::FAILURE;
        }

        $maxSeconds = filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT);
        if ($maxSeconds === false || $maxSeconds < 0 || $maxSeconds > 300) {
            $this->error('Max seconds must be between 0 and 300.');
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $override = $this->option('from-id');
        $manual = $override !== null && $override !== '';
        $fromId = $manual ? filter_var($override, FILTER_VALIDATE_INT)
            : (int) Cache::store('file')->get(self::CACHE_KEY, 0);
        if ($fromId === false || $fromId < 0) {
            $this->error('Invalid --from-id.');
            return self::FAILURE;
        }

        if ($apply && ! config('legacy_attendance.attendance_promotion_enabled', false)) {
            $this->error('LEGACY_SQLSRV_ATTENDANCE_PROMOTER_ENABLED is false; no original writes.');
            return self::FAILURE;
        }
        if ($apply && (! config('legacy_attendance.attendance_write_enabled', false)
            || config('legacy_attendance.attendance_wallclock_timezone') !== 'Asia/Dubai'
            || trim((string) config('database.connections.legacy_sqlsrv_writer.username')) === '')) {
            $this->error('Original SQL writer is not safely configured; zero original writes.');
            return self::FAILURE;
        }

        $lastScanned = (int) $fromId;
        try {
            if (! in_array(config('adms_instance.role'), ['console', 'dual'], true)) {
                throw new RuntimeException('Promoter must run only on the AT2 console or dual instance.');
            }

            $reader = DB::connection('legacy_sqlsrv');
            $original = $reader->selectOne("SELECT CAST(SERVERPROPERTY('ServerName') AS nvarchar(256)) AS server_name, DB_NAME() AS database_name");
            if (($original->database_name ?? '') !== 'Att2000_V4') {
                throw new RuntimeException('Refusing write to unexpected original database.');
            }
            if ($apply) {
                $target = DB::connection('legacy_sqlsrv_writer')->selectOne(
                    "SELECT CAST(SERVERPROPERTY('ServerName') AS nvarchar(256)) AS server_name, DB_NAME() AS database_name"
                );
                if (! $target || $target->server_name !== $original->server_name
                    || $target->database_name !== $original->database_name) {
                    throw new RuntimeException('Original writer and reader do not point to the same SQL Server/database.');
                }
            }

            $registered = $reader->table('dbo.Device')
                ->whereNotNull('DeviceSerialNumber')
                ->pluck('DeviceSerialNumber')
                ->map(fn ($v) => trim((string) $v))->filter()->unique()->flip();

            $branches = Device::query()->get(['id', 'serial_number', 'name'])
                ->filter(fn (Device $d) => ! in_array(trim((string) $d->serial_number), self::EXCLUDED, true))
                ->values();

            if ($branches->count() !== 18) {
                throw new RuntimeException('Branch roster must contain exactly 18 devices; found '.$branches->count());
            }
            $devices = $branches->keyBy('id');
            $missingDevices = $branches->filter(fn (Device $d) => ! $registered->has($d->serial_number));
            if ($missingDevices->isNotEmpty()) {
                throw new RuntimeException('Some branch serials are absent from original dbo.Device; refusing cutover.');
            }

            // This is a process-local authorization only. The original writer
            // still verifies every serial against original dbo.Device.
            if ($apply) {
                config(['legacy_attendance.attendance_write_all_registered' => true]);
            }

            $durable = ! $manual && $checkpoint->isProvisioned();
            if ($durable) {
                if ($apply && ! $checkpoint->lock()) {
                    $this->warn('Another attendance promoter is running; nothing to do in this cycle.');
                    return self::SUCCESS;
                }
                $lastScanned = $checkpoint->load();
                if ($checkpoint->isAheadOfSource()) {
                    $this->warn('Saved position '.$lastScanned.' is above the newest staged id; reading from the start again.');
                    $lastScanned = 0;
                    if ($apply) {
                        $checkpoint->rewind(0);
                    }
                }
            }

            $until = microtime(true) + $maxSeconds;
            do {
                $rows = $this->staged($durable)->where('id', '>', $lastScanned)
                    ->orderBy('id')->limit((int) $limit)->get();
                $done = $open = [];
                try {
                    $this->promote($rows, $devices, $writer, $apply, $open, function (int $id) use (&$lastScanned, &$done, $apply, $manual, $durable): void {
                        $lastScanned = $id;
                        $done[] = $id;
                        // Fallback without the checkpoint tables. The cache tracks scan progress, NOT an
                        // authoritative commit. Losing it is safe: the writer deduplicates.
                        if ($apply && ! $manual && ! $durable) {
                            Cache::store('file')->put(self::CACHE_KEY, $id, now()->addYears(2));
                        }
                    });
                } finally {
                    // After a failure too: rows before it are committed, and the failed row stays above the position.
                    if ($durable && $apply) {
                        $checkpoint->advance($done, $open);
                    }
                }
            } while ($durable && $rows->count() === (int) $limit && microtime(true) < $until);

            if ($durable && $apply) {
                $this->revisit($checkpoint, $devices, $writer);
            }

            $this->line($apply ? 'APPLIED — original INSERTs only' : 'DRY RUN — NO SQL WRITES');
            $this->report($lastScanned);
            if ($manual) {
                $this->warn('Manual --from-id scan did not advance the automatic worker cursor.');
            } elseif (! $durable) {
                $this->warn('Position is kept in the container only. Run docs/sql/adms-attendance-checkpoint.sql to keep it across deployments.');
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Promotion stopped safely at/after staged row '.$lastScanned.': '.$e->getMessage());
            $this->report($lastScanned);
            return self::FAILURE;
        } finally {
            try {
                $checkpoint->unlock();
            } catch (Throwable) {
                // The connection is gone, and SQL Server released the lock with it.
            }
        }
    }

    /** Rows the position has passed: late commits, then punches that were not valid at the time. */
    private function revisit(AttendanceCheckpoint $checkpoint, Collection $devices, LegacyAttendanceWriter $writer): void
    {
        $ids = array_values(array_unique([...$checkpoint->filledGapIds(250), ...$checkpoint->dueRetryIds(250)]));
        if ($ids === []) {
            return;
        }
        $open = [];
        $rows = $this->staged(true)->whereIn('id', $ids)->orderBy('id')->get();
        $before = $this->stats;
        $this->promote($rows, $devices, $writer, true, $open, null);
        $checkpoint->settle($ids, $open);
        $this->line('revisited: '.count($ids).' (inserted '.($this->stats['inserted'] - $before['inserted']).', still open '.count($open).')');
    }

    private function staged(bool $withDeleted)
    {
        // A deleted row is read so that its id is not mistaken for a gap. It is never promoted.
        return AttendanceLog::query()->when($withDeleted, fn ($q) => $q->withTrashed())
            ->select(['id', 'device_id', 'employee_code', 'log_time', 'raw_payload', 'log_type', 'verify_type', 'deleted_at']);
    }

    /**
     * @param  array<int,array{string,string}>  $open  filled with the rows left open: id => [kind, reason]
     * @param  ?callable(int):void  $finished  called after each row in order; null isolates a failing row instead of stopping
     */
    private function promote(Collection $rows, Collection $devices, LegacyAttendanceWriter $writer, bool $apply, array &$open, ?callable $finished): void
    {
        $reader = DB::connection('legacy_sqlsrv');
        $nowLocal = now('Asia/Dubai')->addMinutes(5)->format('Y-m-d H:i:s');
        $lookup = $this->lookup($reader, $rows, $devices);

        foreach ($rows as $row) {
            ++$this->stats['read'];
            try {
                [$outcome, $kind, $reason] = $this->decide($row, $devices, $reader, $lookup, $nowLocal, $writer, $apply) + [1 => null, 2 => null];
                ++$this->stats[$outcome];
            } catch (Throwable $e) {
                if ($finished !== null) {
                    throw $e;
                }
                $this->warn('Staged row '.$row->id.' failed again and will be retried: '.$e->getMessage());
                ++$this->stats['review'];
                [$kind, $reason] = ['retry', 'error'];
            }
            if ($kind !== null) {
                $open[(int) $row->id] = [$kind, $reason];
            }
            if ($finished !== null) {
                $finished((int) $row->id);
            }
        }
    }

    /** @return array{0:string,1?:string,2?:string} counter, and for a row that stays open its kind and reason */
    private function decide(AttendanceLog $row, Collection $devices, $reader, array $lookup, string $nowLocal, LegacyAttendanceWriter $writer, bool $apply): array
    {
        $device = $row->trashed() ? null : $devices->get($row->device_id);
        if ($device === null) {
            return ['excluded'];
        }
        [$serial, $local, $badge] = $this->identity($row, $device);
        if (LegacyAttendanceWriter::isExcludedBadge($badge)) {
            return ['excluded'];
        }

        // Clock history that must never reach the original table.
        if ($local < self::START || ($serial === 'CEG9223661162' && $local < '2026-11-12 17:10:00')) {
            return ['review'];
        }
        if ($badge === '') {
            return ['review', 'held', 'missing_badge'];
        }
        if ($local > $nowLocal) {
            return ['review', 'retry', 'future_time'];
        }
        if (! isset($lookup['known'][$row->id])) {
            return ['review', 'retry', 'unknown_employee'];
        }

        $event = [
            'employee_code' => $badge,
            'log_time' => $row->log_time,
            'raw_payload' => $row->raw_payload,
            'log_type' => $row->log_type,
            'verify_type' => $row->verify_type,
        ];
        try {
            $status = LegacyAttendanceValueMapper::status($event);
        } catch (RuntimeException) {
            // Ambiguous or unsupported punch status stays in ADMS review, rather than mutating original SQL.
            return ['review', 'held', 'ambiguous_status'];
        }
        if (LegacyAttendanceValueMapper::verify($event) === 'Unknown') {
            return ['review', 'held', 'unknown_verify'];
        }

        // Any same badge+device+time but DIFFERENT status is a conflict, not an insertion to auto-approve.
        // Read again just before an insertion: an earlier row of this batch may have been the first one.
        $existing = $lookup['existing'][$row->id] ?? $reader->table('dbo.Attendance')
            ->where('BadgeNumber', $badge)
            ->where('DeviceSerialNumber', $serial)
            ->where('VerifyTime', $local)->pluck('Status')->all();
        if ($existing !== []) {
            return in_array($status, array_map(static fn ($v): string => trim((string) $v), $existing), true)
                ? ['already_present'] : ['review', 'held', 'conflict'];
        }
        if (! $apply) {
            return ['candidate'];
        }

        return [$writer->persist($device, collect([$event])) > 0 ? 'inserted' : 'already_present'];
    }

    /**
     * Reads employees and existing punches for the whole batch in two queries. SQL Server does
     * the comparison, so collation and date rules are the same as in a query for one row.
     *
     * @return array{known:array<int,true>,existing:array<int,list<?string>>} by staged id
     */
    private function lookup($reader, Collection $rows, Collection $devices): array
    {
        $found = ['known' => [], 'existing' => []];
        $keys = [];
        foreach ($rows as $row) {
            $device = $row->trashed() ? null : $devices->get($row->device_id);
            if ($device !== null) {
                $keys[(int) $row->id] = $this->identity($row, $device);
            }
        }
        $keys = array_filter($keys, static fn (array $k): bool => $k[1] >= self::START && $k[2] !== '');

        foreach (array_chunk($keys, 500, true) as $chunk) {
            $bind = [];
            foreach ($chunk as [$serial, $local, $badge]) {
                array_push($bind, $badge, $serial, $local);
            }
            $values = implode(',', array_map(static fn (int $id): string => "($id,?,?,?)", array_keys($chunk)));
            foreach ($reader->select("SELECT DISTINCT k.id FROM (VALUES $values) k(id, badge, serial, punched) JOIN dbo.Employee e ON e.BadgeNumber = k.badge", $bind) as $r) {
                $found['known'][(int) $r->id] = true;
            }
            foreach ($reader->select("SELECT k.id, a.Status FROM (VALUES $values) k(id, badge, serial, punched)
                JOIN dbo.Attendance a ON a.BadgeNumber = k.badge AND a.DeviceSerialNumber = k.serial AND a.VerifyTime = k.punched", $bind) as $r) {
                $found['existing'][(int) $r->id][] = $r->Status;
            }
        }

        return $found;
    }

    /** @return array{string,string,string} serial, device-local time, badge */
    private function identity(AttendanceLog $row, Device $device): array
    {
        return [
            trim((string) $device->serial_number),
            CarbonImmutable::instance($row->log_time)->setTimezone('Asia/Dubai')->format('Y-m-d H:i:s'),
            trim((string) $row->employee_code),
        ];
    }

    private function report(int $lastScanned): void
    {
        foreach ($this->stats as $name => $value) {
            $this->line($name.': '.$value);
        }
        $this->line('cursor_after_id: '.$lastScanned);
    }
}
