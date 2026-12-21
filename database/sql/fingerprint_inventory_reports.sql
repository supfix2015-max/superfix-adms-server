SET XACT_ABORT ON;
IF OBJECT_ID(N'adms.fingerprint_sync_reviews', N'U') IS NULL
BEGIN
    RAISERROR('Select the existing ADMS database.',16,1);
    RETURN;
END;
BEGIN TRANSACTION;
IF OBJECT_ID(N'adms.fingerprint_inventory_reports',N'U') IS NULL
BEGIN
    CREATE TABLE adms.fingerprint_inventory_reports (
        id bigint IDENTITY(1,1) PRIMARY KEY,
        archive_digest char(64) NOT NULL UNIQUE,
        captured_at bigint NOT NULL,
        encrypted_index varchar(max) NOT NULL,
        imported_at datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
END;
IF DATABASE_PRINCIPAL_ID('adms_v2_app') IS NOT NULL
    GRANT SELECT, INSERT ON adms.fingerprint_inventory_reports TO [adms_v2_app];
COMMIT TRANSACTION;
