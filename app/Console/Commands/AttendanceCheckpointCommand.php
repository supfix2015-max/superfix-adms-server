<?php

namespace App\Console\Commands;

use App\Services\AttendanceCheckpoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Shows where the attendance promoter stands and which staged punches are still open. */
final class AttendanceCheckpointCommand extends Command
{
    protected $signature = 'adms:attendance-checkpoint
        {--rewind= : Move the position back to this staged id, 0 to check every row again. Finished punches are not repeated}';

    protected $description = 'Show the saved position of the attendance promoter (read-only without --rewind)';

    public function handle(AttendanceCheckpoint $checkpoint): int
    {
        try {
            if (! $checkpoint->isProvisioned()) {
                $this->warn('Not provisioned: the position is kept in the container only. Run docs/sql/adms-attendance-checkpoint.sql.');

                return self::FAILURE;
            }

            $rewind = $this->option('rewind');
            if ($rewind !== null) {
                $to = filter_var($rewind, FILTER_VALIDATE_INT);
                if ($to === false) {
                    $this->error('Invalid --rewind.');

                    return self::FAILURE;
                }
                if (! $checkpoint->lock()) {
                    $this->error('The promoter is running; try again in a moment.');

                    return self::FAILURE;
                }
                try {
                    $checkpoint->load();
                    $checkpoint->rewind($to);
                } finally {
                    $checkpoint->unlock();
                }
            }

            $s = $checkpoint->summary();
            $this->line('position: '.$s['position'].' (saved '.$s['updated_at'].' UTC)');
            $this->line('waiting above it: '.$s['backlog']);
            foreach ($s['items'] as $item) {
                $this->line($item->kind.' / '.$item->reason.': '.$item->entries.' (oldest '.$item->oldest.' UTC)');
            }

            $unknown = DB::connection('sqlsrv')->select("SELECT l.employee_code AS badge, d.name AS device, COUNT_BIG(*) AS punches,
                    MIN(l.log_time) AS first_punch, MAX(l.log_time) AS last_punch
                FROM adms.attendance_checkpoint_items i
                JOIN adms.attendance_logs l ON l.id = i.first_id
                LEFT JOIN adms.devices d ON d.id = l.device_id
                WHERE i.name = ? AND i.reason = 'unknown_employee'
                GROUP BY l.employee_code, d.name ORDER BY COUNT_BIG(*) DESC", [AttendanceCheckpoint::NAME]);
            if ($unknown !== []) {
                $this->line('Badges that are not in dbo.Employee (their punches follow automatically once the badge exists):');
                $this->table(['Badge', 'Device', 'Punches', 'First', 'Last'], array_map(static fn ($r): array => (array) $r, $unknown));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
