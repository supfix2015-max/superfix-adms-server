<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    protected $connection = 'sqlsrv';

    // SQL Server owns the one transaction. A nested Laravel savepoint
    // can hide the original error if the driver has already rolled back.
    public $withinTransaction = false;

    public function up(): void
    {
        // One atomic cutover. Do not reset the baseline on a redeploy.
        $db = DB::connection('sqlsrv');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('Run this migration outside any existing transaction.');
        }

        $db->unprepared(<<<'SQL'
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
SQL);
    }

    public function down(): void
    {
        throw new LogicException('Retain the original fingerprint baseline across application rollbacks.');
    }
};
