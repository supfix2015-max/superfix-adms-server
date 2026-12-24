/* Run as DBA in Att2000_V4. Lets the office terminal be the source of a NEW employee record.
   Only the terminal check inside adms.register_device_employee changes. No table, row, grant or owner changes.
   The procedure still inserts new badges only and never changes an existing employee. Safe to run again. */
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
SET LOCK_TIMEOUT 5000;
IF DB_NAME()<>N'Att2000_V4' THROW 51111,'Wrong database.',1;
DECLARE @proc int=OBJECT_ID(N'adms.register_device_employee',N'P'), @def nvarchar(max), @context int, @after int,
        @old nvarchar(200)=N'OR NOT EXISTS(SELECT 1 FROM dbo.Device WHERE DeviceSerialNumber=@serial)',
        @new nvarchar(200)=N'OR NOT (@serial=N''BZD5261200843'' OR EXISTS(SELECT 1 FROM dbo.Device WHERE DeviceSerialNumber=@serial))',
        @at int;
SELECT @def=definition,@context=execute_as_principal_id FROM sys.sql_modules WHERE object_id=@proc;
IF @def IS NULL THROW 51112,'Registration procedure not found.',1;
IF CHARINDEX(@new,@def)>0
BEGIN
    PRINT 'ALREADY ALLOWED - no change';
    RETURN;
END;
SET @at=CHARINDEX(@old,@def);
IF @at=0 OR CHARINDEX(@old,@def,@at+1)>0
    OR CHARINDEX(N'INSERT dbo.Employee(BadgeNumber,NAME)',@def)=0 OR CHARINDEX(N'WHERE BadgeNumber=@badge',@def)=0
    THROW 51113,'Unexpected procedure text. Nothing changed.',1;
SET @def=STUFF(@def,@at,LEN(@old),@new);
SET @at=CHARINDEX(N'CREATE',@def);
SET @after=CHARINDEX(N'PROCEDURE',@def);
IF @at=0 OR @after NOT BETWEEN @at+7 AND @at+20 THROW 51114,'Unexpected procedure header. Nothing changed.',1;
SET @def=STUFF(@def,@at,@after-@at,N'ALTER ');
BEGIN TRANSACTION;
EXEC sys.sp_executesql @def;
IF NOT EXISTS(SELECT 1 FROM sys.sql_modules WHERE object_id=@proc AND CHARINDEX(@new,definition)>0
    AND ISNULL(execute_as_principal_id,0)=ISNULL(@context,0) AND uses_quoted_identifier=1 AND uses_ansi_nulls=1) THROW 51115,'Verification failed.',1;
COMMIT TRANSACTION;
PRINT 'OFFICE TERMINAL ALLOWED';
