# Attendance promoter: saved position

`adms:attendance-promote` moves staged punches from `adms.attendance_logs` to `dbo.Attendance`. It used to keep its
position in the container's file cache, so every deployment started again at row 0 and branch punches reached
`dbo.Attendance` and ZenHR only after all staged rows had been read again.

The position now lives in `adms.attendance_checkpoints`, in the same database as the staged rows. A backup and
restore therefore keeps both consistent.

## Why a position alone is not enough

Reading everything again on each deployment also repaired what the position had skipped. With a lasting position that
repair has to be explicit. Whatever is passed without being finished is written to `adms.attendance_checkpoint_items`
in the same transaction as the new position:

| Kind | Meaning | What happens |
| --- | --- | --- |
| `gap` | Ids that were not visible: another upload had not committed yet, or was rolled back | Checked every cycle, dropped after 24 hours |
| `retry` | Badge not in `dbo.Employee`, or a time ahead of the clock | Tried again every 10 minutes |
| `held` | Contradicts an existing punch, or has an unknown status, method or badge | Kept for a person to decide |

Not listed, because the answer never changes: punches before 2026-11-03, Hili punches before its clock was corrected,
terminals outside the 18 branches, and test users.

Test users are the badges in `LEGACY_SQLSRV_ATTENDANCE_EXCLUDED_BADGES` (default `505050`). Their punches stay in
`adms.attendance_logs`. They never reach `dbo.Attendance` or the ZenHR outbox, even if the badge is added to
`dbo.Employee`.

## Order of writes

1. The punch is committed to `dbo.Attendance` by `LegacyAttendanceWriter`, unchanged, which refuses duplicates.
2. The position and the list are committed together.

A crash between the two repeats at most one batch, and the writer finds those punches already present. One promoter
runs at a time: SQL Server holds the lock and frees it if the process dies.

## Installing

1. Back up `Att2000_V4`.
2. Run `docs/sql/adms-attendance-checkpoint.sql` as the DBA. It adds two tables and changes nothing else. The running version ignores them.
3. Deploy.
4. The first run reads every staged row once more, to build the list. Later deployments do not.

If step 2 is missed, the command prints a warning and behaves as before.

## Checking

`php artisan adms:attendance-checkpoint` shows the position, the rows waiting above it, and the open punches with
their badges. It writes nothing.

`--rewind=0` checks every staged row again. Use it after a change to the branch list, because punches of excluded
terminals are not kept in the list. Punches that were removed from `dbo.Attendance` by hand come back when they are read again.

## Things to know

- When a missing badge is added to `dbo.Employee`, all its waiting punches follow within about 10 minutes and are then
  eligible for ZenHR, like any other punch.
- Rolling back to the previous image is safe. That version ignores the tables and reads everything again. When the
  new version returns, it continues from its saved position.

## Tests

`tests/AttendanceCheckpoint/run.php` creates a disposable database on a SQL Server of the same machine. It refuses any
other host, and any `Att2000_V4` that it did not create.
