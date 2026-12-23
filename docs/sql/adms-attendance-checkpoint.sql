/*
One-time DBA script, safe to run again. Adds two small tables to Att2000_V4.adms and nothing else.
They hold the position of the attendance worker (adms:attendance-promote), so that a new container
continues where the previous one stopped. No dbo object and no existing adms table is changed.

Run it BEFORE deploying the code that uses it. The code deployed before it ignores these tables.
Without these tables the new code keeps the previous behaviour (position in the container's file cache).
*/
USE [Att2000_V4];
GO
SET XACT_ABORT ON;
IF DB_NAME() <> N'Att2000_V4'
    THROW 51060, 'Unexpected database; abort', 1;
IF OBJECT_ID(N'adms.attendance_logs', N'U') IS NULL
    THROW 51061, 'Missing adms.attendance_logs; abort', 1;

BEGIN TRANSACTION;

IF OBJECT_ID(N'adms.attendance_checkpoints', N'U') IS NULL
BEGIN
    CREATE TABLE [adms].[attendance_checkpoints] (
        [name] varchar(64) NOT NULL CONSTRAINT [PK_adms_attendance_checkpoints] PRIMARY KEY,
        -- Every adms.attendance_logs row up to this id is finished or is listed in attendance_checkpoint_items.
        [last_id] bigint NOT NULL CONSTRAINT [DF_adms_attendance_checkpoints_last] DEFAULT (0),
        [revision] bigint NOT NULL CONSTRAINT [DF_adms_attendance_checkpoints_revision] DEFAULT (0),
        [updated_at] datetime2(3) NOT NULL CONSTRAINT [DF_adms_attendance_checkpoints_updated] DEFAULT SYSUTCDATETIME(),
        CONSTRAINT [CK_adms_attendance_checkpoints_last] CHECK ([last_id] >= 0)
    );
END;

IF OBJECT_ID(N'adms.attendance_checkpoint_items', N'U') IS NULL
BEGIN
    CREATE TABLE [adms].[attendance_checkpoint_items] (
        [name] varchar(64) NOT NULL,
        [first_id] bigint NOT NULL,
        [last_id] bigint NOT NULL,
        -- gap:   ids that were not visible when the position passed them (another transaction may still commit them)
        -- retry: a punch that can become valid later, such as a badge not yet in dbo.Employee
        -- held:  a punch that needs a person to decide
        [kind] varchar(8) NOT NULL,
        [reason] varchar(32) NOT NULL,
        [attempts] int NOT NULL CONSTRAINT [DF_adms_attendance_items_attempts] DEFAULT (0),
        [created_at] datetime2(3) NOT NULL CONSTRAINT [DF_adms_attendance_items_created] DEFAULT SYSUTCDATETIME(),
        [next_at] datetime2(3) NOT NULL CONSTRAINT [DF_adms_attendance_items_next] DEFAULT SYSUTCDATETIME(),
        CONSTRAINT [PK_adms_attendance_checkpoint_items] PRIMARY KEY ([name], [first_id]),
        CONSTRAINT [FK_adms_attendance_items_checkpoint] FOREIGN KEY ([name]) REFERENCES [adms].[attendance_checkpoints] ([name]),
        CONSTRAINT [CK_adms_attendance_items_range] CHECK ([last_id] >= [first_id] AND ([kind] = 'gap' OR [last_id] = [first_id])),
        CONSTRAINT [CK_adms_attendance_items_kind] CHECK ([kind] IN ('gap', 'retry', 'held'))
    );
    CREATE INDEX [IX_adms_attendance_items_due] ON [adms].[attendance_checkpoint_items] ([name], [kind], [next_at]);
END;

-- Starts at 0 on purpose: the first run checks every staged row once and builds the list of unfinished ones.
IF NOT EXISTS (SELECT 1 FROM [adms].[attendance_checkpoints] WHERE [name] = 'attendance-promoter')
    INSERT INTO [adms].[attendance_checkpoints] ([name]) VALUES ('attendance-promoter');

IF DATABASE_PRINCIPAL_ID(N'adms_v2_app') IS NOT NULL
BEGIN
    GRANT SELECT, UPDATE ON [adms].[attendance_checkpoints] TO [adms_v2_app];
    GRANT SELECT, INSERT, UPDATE, DELETE ON [adms].[attendance_checkpoint_items] TO [adms_v2_app];
END;

COMMIT;
SELECT [name], [last_id], [updated_at] FROM [adms].[attendance_checkpoints];
GO
