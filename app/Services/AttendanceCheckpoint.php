<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Durable position of the attendance promoter, kept in SQL Server next to the staged
 * punches (docs/sql/adms-attendance-checkpoint.sql), so it survives a new container.
 *
 * A position alone would lose punches once it no longer starts again at 0 on every
 * deployment. Whatever it passes without finishing is therefore listed beside it, in the
 * same transaction: ids that were not visible yet, punches to retry, punches for a person.
 *
 * The position is saved AFTER the original rows are committed. A crash in between repeats
 * at most one batch, and LegacyAttendanceWriter finds those rows already present.
 */
final class AttendanceCheckpoint
{
    public const NAME = 'attendance-promoter';

    /** An id missing for this long was rolled back: no reception request stays open for hours. */
    public const GAP_HOURS = 24;

    public const RETRY_MINUTES = 10;

    private const STATE = 'adms.attendance_checkpoints';
    private const ITEMS = 'adms.attendance_checkpoint_items';

    private int $lastId = 0;
    private int $revision = 0;
    private bool $locked = false;

    public function isProvisioned(): bool
    {
        $r = $this->db()->selectOne("SELECT OBJECT_ID(N'adms.attendance_checkpoints', N'U') AS s,
            OBJECT_ID(N'adms.attendance_checkpoint_items', N'U') AS i");

        return $r !== null && $r->s !== null && $r->i !== null;
    }

    /** One promoter at a time, also while an old and a new container overlap. SQL Server frees it if the process dies. */
    public function lock(): bool
    {
        $r = $this->db()->selectOne("SET NOCOUNT ON; DECLARE @r int;
            EXEC @r = sp_getapplock @Resource = N'adms:attendance-promoter', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0;
            SELECT @r AS r;");

        return $this->locked = $r !== null && (int) $r->r >= 0;
    }

    public function unlock(): void
    {
        if ($this->locked) {
            $this->locked = false;
            $this->db()->statement("IF APPLOCK_MODE('public', N'adms:attendance-promoter', 'Session') <> 'NoLock'
                EXEC sp_releaseapplock @Resource = N'adms:attendance-promoter', @LockOwner = 'Session'");
        }
    }

    public function load(): int
    {
        $row = $this->db()->table(self::STATE)->where('name', self::NAME)->first(['last_id', 'revision']);
        if ($row === null) {
            throw new RuntimeException('Attendance checkpoint row is missing; run docs/sql/adms-attendance-checkpoint.sql again.');
        }
        $this->revision = (int) $row->revision;

        return $this->lastId = (int) $row->last_id;
    }

    /** True when the staging table numbers its rows below the saved position, for example after it was recreated. */
    public function isAheadOfSource(): bool
    {
        $r = $this->db()->selectOne("SELECT CAST(IDENT_CURRENT(N'adms.attendance_logs') AS bigint) AS id");
        if ($r === null || $r->id === null) {
            throw new RuntimeException('Cannot read the current id of adms.attendance_logs.');
        }

        return $this->lastId > (int) $r->id;
    }

    /** Going back is always safe: finished punches are recognised in dbo.Attendance. Going forward is refused. */
    public function rewind(int $toId): void
    {
        if ($toId < 0 || $toId > $this->lastId) {
            throw new RuntimeException('The checkpoint can only move back.');
        }
        // A gap that spans the target must be read again as a whole.
        $gap = $this->items()->where('kind', 'gap')->where('first_id', '<=', $toId)->where('last_id', '>', $toId)->value('first_id');
        $toId = $gap === null ? $toId : (int) $gap - 1;
        $this->move($toId, function () use ($toId): void {
            $this->items()->where('last_id', '>', $toId)->delete();
        });
    }

    /**
     * Saves a finished stretch: the new position plus everything it leaves open.
     *
     * @param  list<int>  $seenIds  every id read above the current position, ascending
     * @param  array<int,array{string,string}>  $open  id => [kind, reason]
     */
    public function advance(array $seenIds, array $open): void
    {
        if ($seenIds === []) {
            return;
        }
        $rows = [];
        $expected = $this->lastId + 1;
        foreach ($seenIds as $id) {
            if ($id < $expected) {
                throw new RuntimeException('Staged attendance ids are not ascending.');
            }
            if ($id > $expected) {
                $rows[] = $this->item($expected, $id - 1, 'gap', 'not_visible');
            }
            if (isset($open[$id])) {
                $rows[] = $this->item($id, $id, ...$open[$id]);
            }
            $expected = $id + 1;
        }

        $this->move($expected - 1, function () use ($rows): void {
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->db()->table(self::ITEMS)->insert($chunk);
            }
        });
    }

    /** @return list<int> staged ids that appeared inside a stretch the position had already passed */
    public function filledGapIds(int $limit): array
    {
        $this->items()->where('kind', 'gap')
            ->whereRaw('created_at < DATEADD(hour, ?, SYSUTCDATETIME())', [-self::GAP_HOURS])->delete();

        return array_map(static fn ($r): int => (int) $r->id, $this->db()->select(
            'SELECT TOP ('.$limit.') l.id FROM '.self::ITEMS.' g JOIN adms.attendance_logs l ON l.id BETWEEN g.first_id AND g.last_id
             WHERE g.name = ? AND g.kind = ? ORDER BY l.id', [self::NAME, 'gap']));
    }

    /** @return list<int> */
    public function dueRetryIds(int $limit): array
    {
        return $this->items()->where('kind', 'retry')->whereRaw('next_at <= SYSUTCDATETIME()')
            ->orderBy('next_at')->orderBy('first_id')->limit($limit)
            ->pluck('first_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * Records the outcome of rows found through filledGapIds() or dueRetryIds().
     *
     * @param  list<int>  $ids
     * @param  array<int,array{string,string}>  $open  id => [kind, reason]; an id that is absent is finished
     */
    public function settle(array $ids, array $open): void
    {
        $this->db()->transaction(function () use ($ids, $open): void {
            foreach ($ids as $id) {
                $gap = $this->items()->where('kind', 'gap')->where('first_id', '<=', $id)->where('last_id', '>=', $id)
                    ->first(['first_id', 'last_id', 'created_at']);
                if ($gap !== null) {
                    // Keep watching the rest of the gap, with its original age.
                    $this->items()->where('first_id', $gap->first_id)->delete();
                    foreach ([[(int) $gap->first_id, $id - 1], [$id + 1, (int) $gap->last_id]] as [$a, $b]) {
                        if ($a <= $b) {
                            $this->db()->table(self::ITEMS)->insert($this->item($a, $b, 'gap', 'not_visible') + ['created_at' => $gap->created_at]);
                        }
                    }
                    if (isset($open[$id])) {
                        $this->db()->table(self::ITEMS)->insert($this->item($id, $id, ...$open[$id]));
                    }
                } elseif (isset($open[$id])) {
                    $this->items()->where('first_id', $id)->update(['kind' => $open[$id][0], 'reason' => $open[$id][1],
                        'attempts' => DB::raw('attempts + 1'),
                        'next_at' => DB::raw('DATEADD(minute, '.self::RETRY_MINUTES.', SYSUTCDATETIME())')]);
                } else {
                    $this->items()->where('first_id', $id)->delete();
                }
            }
        }, 1);
    }

    /** Read-only figures for adms:attendance-checkpoint. */
    public function summary(): array
    {
        $position = $this->load();

        return [
            'position' => $position,
            'updated_at' => $this->db()->table(self::STATE)->where('name', self::NAME)->value('updated_at'),
            'backlog' => (int) $this->db()->table('adms.attendance_logs')->where('id', '>', $position)->count(),
            'items' => $this->items()->select('kind', 'reason')
                ->selectRaw('COUNT_BIG(*) AS entries, MIN(created_at) AS oldest')
                ->groupBy('kind', 'reason')->orderBy('kind')->orderBy('reason')->get()->all(),
        ];
    }

    /** Position and list change together or not at all. */
    private function move(int $to, \Closure $items): void
    {
        $this->db()->transaction(function () use ($to, $items): void {
            // Guarded by the values read at the start, so a second process can never overwrite newer progress.
            $changed = $this->db()->table(self::STATE)->where('name', self::NAME)
                ->where('last_id', $this->lastId)->where('revision', $this->revision)
                ->update(['last_id' => $to, 'revision' => $this->revision + 1, 'updated_at' => DB::raw('SYSUTCDATETIME()')]);
            if ($changed !== 1) {
                throw new RuntimeException('Attendance checkpoint was changed by another process; nothing was saved.');
            }
            $items();
        }, 1);
        $this->lastId = $to;
        $this->revision++;
    }

    private function item(int $first, int $last, string $kind, string $reason): array
    {
        return ['name' => self::NAME, 'first_id' => $first, 'last_id' => $last, 'kind' => $kind, 'reason' => $reason];
    }

    private function items()
    {
        return $this->db()->table(self::ITEMS)->where('name', self::NAME);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('sqlsrv');
    }
}
