-- Run once in the ADMS database using a DBA connection.
SET XACT_ABORT ON;
IF DB_NAME() <> N'Att2000_V4' OR OBJECT_ID(N'adms.employee_biometrics',N'U') IS NULL
    OR OBJECT_ID(N'adms.employee_registration_requests',N'U') IS NULL
    OR OBJECT_ID(N'adms.register_device_employee',N'P') IS NULL
    OR DATABASE_PRINCIPAL_ID(N'adms_v2_app') IS NULL
    THROW 51101, 'Check ADMS database and employee registration prerequisites.', 1;
BEGIN TRANSACTION;
IF OBJECT_ID(N'adms.fingerprint_identity_links',N'U') IS NULL
BEGIN
    CREATE TABLE adms.fingerprint_identity_links (
        source_biometric_id bigint NOT NULL,
        source_device_id bigint NOT NULL,
        source_code nvarchar(32) NOT NULL,
        finger_slot tinyint NOT NULL CHECK (finger_slot BETWEEN 0 AND 9),
        version_hash varchar(64) NOT NULL,
        directory_code nvarchar(32) NOT NULL,
        directory_name nvarchar(160) NOT NULL,
        reviewed_by bigint NOT NULL,
        created_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME(),
        PRIMARY KEY(source_biometric_id, version_hash),
        UNIQUE(source_code, finger_slot, version_hash),
        CHECK (source_code <> directory_code)
    );
    CREATE INDEX IX_fp_identity_source ON adms.fingerprint_identity_links(source_device_id,source_code);
END;
GRANT SELECT, INSERT ON adms.fingerprint_identity_links TO [adms_v2_app];
COMMIT TRANSACTION;
SELECT 'Fingerprint identity links ready' AS result;
