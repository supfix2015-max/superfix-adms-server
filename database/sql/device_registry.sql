SET XACT_ABORT ON;
IF DB_NAME()<>N'Att2000_V4' OR OBJECT_ID(N'adms.devices',N'U') IS NULL
    OR OBJECT_ID(N'adms.employee_enrollments',N'U') IS NULL OR DATABASE_PRINCIPAL_ID(N'adms_v2_app') IS NULL
    THROW 50001,'Expected the ADMS database, enrollment table and application user.',1;
BEGIN TRANSACTION;
IF OBJECT_ID(N'adms.device_registry',N'U') IS NULL
BEGIN
    CREATE TABLE adms.device_registry (
        serial varchar(64) NOT NULL PRIMARY KEY,
        branch nvarchar(120) NULL,
        model nvarchar(60) NULL,
        state varchar(12) NOT NULL CHECK(state IN ('inherited','pending','approved','paused','rejected')),
        attendance bit NULL, fingerprints bit NULL, preview bit NULL, enrollment bit NULL, sync_out bit NULL,
        last_ip varchar(45) NULL, previous_ip varchar(45) NULL,
        last_contact bigint NULL, overlap_at bigint NULL,
        revision int NOT NULL DEFAULT 0,
        changed_by bigint NULL, changed_at datetime2 NULL
    );
END;
IF OBJECT_ID(N'adms.device_registry_events',N'U') IS NULL
BEGIN
    CREATE TABLE adms.device_registry_events (
        id bigint IDENTITY PRIMARY KEY, serial varchar(64) NOT NULL,
        event_name varchar(40) NOT NULL, detail nvarchar(512) NULL,
        actor bigint NULL, recorded_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
    CREATE INDEX registry_history ON adms.device_registry_events(serial,id DESC);
END;
GRANT SELECT,INSERT,UPDATE ON adms.device_registry TO adms_v2_app;
GRANT SELECT,INSERT ON adms.device_registry_events TO adms_v2_app;
COMMIT;
