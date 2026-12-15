-- DBA fallback only if the migration account lacks DDL rights.
-- Use the ADMS database, in a dedicated session outside a transaction.
-- Run the targeted Laravel migration afterwards to record completion.
IF @@TRANCOUNT <> 0 OR OBJECT_ID(N'adms.employee_biometrics', N'U') IS NULL
BEGIN
    RAISERROR('Confirm ADMS database, source visibility and transaction state.',16,1);
    RETURN;
END;
BEGIN TRY
    BEGIN TRANSACTION;
    IF OBJECT_ID(N'adms.fingerprint_baseline', N'U') IS NULL
    BEGIN
        CREATE TABLE adms.fingerprint_baseline (
            employee_code nvarchar(64) NOT NULL,
            finger_slot int NOT NULL,
            version_hash varchar(64) NOT NULL,
            PRIMARY KEY (employee_code, finger_slot, version_hash)
        );
        INSERT INTO adms.fingerprint_baseline(employee_code, finger_slot, version_hash)
        SELECT DISTINCT employee_code, UNICODE(CONVERT(nvarchar(64), template_index)) - 48,
            CONVERT(varchar(64), HASHBYTES('SHA2_256', CONVERT(varchar(max), template_data)), 2)
        FROM adms.employee_biometrics WITH (TABLOCKX, HOLDLOCK)
        WHERE biometric_type = 'fingerprint' AND DATALENGTH(template_data) > 0
          AND (is_valid IS NULL OR is_valid = 1)
          AND LEN(employee_code) BETWEEN 1 AND 32
          AND DATALENGTH(CONVERT(nvarchar(64), template_index)) = 2 AND UNICODE(CONVERT(nvarchar(64), template_index)) BETWEEN 48 AND 57;
    END
    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
SELECT COUNT_BIG(*) AS baseline_versions FROM adms.fingerprint_baseline;
