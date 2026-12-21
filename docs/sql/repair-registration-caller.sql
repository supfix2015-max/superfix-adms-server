-- One-time DBA repair. Only the execution context of the enrollment procedure changes.
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET LOCK_TIMEOUT 5000;
IF DB_NAME()<>N'Att2000_V4' THROW 51101,'Wrong database.',1;
DECLARE @proc int=OBJECT_ID(N'adms.register_device_employee',N'P'),
        @emp int=OBJECT_ID(N'dbo.Employee',N'U'), @dev int=OBJECT_ID(N'dbo.Device',N'U'),
        @def nvarchar(max), @context int, @probe nvarchar(32), @sn nvarchar(80),
        @old nvarchar(100)=N'EXECUTE AS ''dbo''', @where int, @asWriter bit=0;
IF (SELECT COUNT(*) FROM sys.objects o JOIN sys.schemas s ON o.schema_id=s.schema_id
    WHERE o.object_id IN (@proc,@emp,@dev) AND COALESCE(o.principal_id,s.principal_id)=USER_ID(N'dbo'))<>3
    THROW 51102,'Expected procedure and both tables with matching dbo ownership.',1;
IF USER_ID(N'adms_attendance_writer') IS NULL THROW 51103,'Missing registration writer.',1;
IF EXISTS(SELECT 1 FROM sys.crypt_properties WHERE class=1 AND major_id=@proc)
    THROW 51104,'Signed module: stop for DBA review.',1;
SELECT @def=definition,@context=execute_as_principal_id FROM sys.sql_modules WHERE object_id=@proc;
IF @def IS NULL THROW 51105,'Procedure text unavailable.',1;
IF @context IS NULL
BEGIN
    PRINT 'ALREADY_CALLER - no change';
    RETURN;
END;
SET @where=CHARINDEX(@old,@def);
IF @context<>USER_ID(N'dbo') OR @where=0 OR @where>400 OR CHARINDEX(@old,@def,@where+1)>0
    OR LEFT(@def,6)<>N'CREATE' OR CHARINDEX(N'PROCEDURE adms.register_device_employee',@def) NOT BETWEEN 7 AND 32
    OR CHARINDEX(N'WHERE BadgeNumber=@badge',@def)=0 OR CHARINDEX(N'IF @found=0',@def)=0
    OR CHARINDEX(N'INSERT dbo.Employee(BadgeNumber,NAME)',@def)=0
    THROW 51106,'Unexpected procedure text. Nothing changed.',1;
SET @def=STUFF(@def,@where,LEN(@old),N'EXECUTE AS CALLER');
IF CHARINDEX(N'CREATE OR ALTER PROCEDURE',@def)=1
    SET @def=STUFF(@def,1,15,N'ALTER');
ELSE
    SET @def=STUFF(@def,1,6,N'ALTER');
BEGIN TRY
    BEGIN TRANSACTION;
    EXEC sys.sp_executesql @def;
    IF NOT EXISTS(SELECT 1 FROM sys.sql_modules WHERE object_id=@proc AND execute_as_principal_id IS NULL)
        THROW 51107,'Execution context verification failed.',1;
    -- Hold an existing record; use only the existing-badge path, never a new registration.
    SELECT TOP (1) @probe=BadgeNumber FROM dbo.Employee WITH (UPDLOCK,HOLDLOCK)
        WHERE LEN(BadgeNumber) BETWEEN 1 AND 32 AND DATALENGTH(CONVERT(nvarchar(max),BadgeNumber))<=64
        AND BadgeNumber COLLATE Latin1_General_100_BIN2 NOT LIKE N'%[^0-9]%';
    SELECT TOP (1) @sn=DeviceSerialNumber FROM dbo.Device WITH (HOLDLOCK) WHERE LEN(DeviceSerialNumber) BETWEEN 1 AND 80;
    IF @probe IS NULL OR @sn IS NULL THROW 51108,'No existing badge or terminal for read-only test.',1;
    DECLARE @result TABLE(state varchar(24),existing_name nvarchar(160));
    EXECUTE AS USER=N'adms_attendance_writer';
    SET @asWriter=1;
    INSERT INTO @result EXEC adms.register_device_employee @badge=@probe,@name=N'Check',@serial=@sn;
    REVERT;
    SET @asWriter=0;
    IF (SELECT COUNT(*) FROM @result)<>1 OR NOT EXISTS(SELECT 1 FROM @result WHERE state IN ('existing','duplicate'))
        THROW 51109,'Unexpected test result.',1;
    COMMIT TRANSACTION;
    PRINT 'REGISTRATION_CALLER_VERIFIED';
END TRY
BEGIN CATCH
    IF @asWriter=1 REVERT;
    IF XACT_STATE()<>0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
GO
