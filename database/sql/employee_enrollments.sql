SET XACT_ABORT ON;
IF OBJECT_ID(N'adms.fingerprint_sync_reviews',N'U') IS NULL OR OBJECT_ID(N'dbo.Employee',N'U') IS NULL
    THROW 50001,'Select the existing ADMS and attendance database.',1;
BEGIN TRANSACTION;
IF OBJECT_ID(N'adms.employee_enrollments',N'U') IS NULL
BEGIN
    CREATE TABLE adms.employee_enrollments (
        id int IDENTITY(1,1) PRIMARY KEY CHECK (id < 50000000),
        badge varchar(32) NOT NULL,
        employee_name varchar(40) NOT NULL,
        device_id bigint NOT NULL,
        serial varchar(100) NOT NULL,
        finger tinyint NOT NULL CHECK(finger <= 9),
        state varchar(24) NOT NULL,
        created_by bigint NOT NULL,
        created_epoch bigint NOT NULL,
        sent_epoch bigint NULL,
        ack_code int NULL,
        source_id bigint NULL,
        version_hash char(64) NULL,
        updated_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
    CREATE INDEX enrollment_terminal ON adms.employee_enrollments(device_id,state,created_epoch);
    CREATE INDEX enrollment_badge ON adms.employee_enrollments(badge,finger);
END;
IF DATABASE_PRINCIPAL_ID(N'adms_v2_app') IS NOT NULL
    GRANT SELECT,INSERT,UPDATE ON adms.employee_enrollments TO adms_v2_app;
COMMIT;
