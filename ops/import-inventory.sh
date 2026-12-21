#!/usr/bin/env bash
# Run on the Docker host as an authorized database administrator.
set -euo pipefail
umask 077
: "${APP:?Set APP to the ADMS container}"
: "${SQL_CONTAINER:?Set SQL_CONTAINER to the ADMS SQL Server container}"
cd "${1:?Supply the root-only export directory}"
sha256sum --check inventory.sha256
docker exec -i "$APP" php -d memory_limit=512M ops/archive-preview.php verify < inventory.enc
database=$(docker exec "$APP" php -r '
require "vendor/autoload.php";
$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db=Illuminate\Support\Facades\DB::connection("sqlsrv");
if (!$db->selectOne("SELECT OBJECT_ID(N\x27adms.fingerprint_sync_reviews\x27, N\x27U\x27) AS oid")->oid) exit(2);
echo $db->selectOne("SELECT DB_NAME() AS dbname")->dbname;
')
[[ "$database" =~ ^[A-Za-z0-9_-]+$ ]] || { echo 'Could not verify ADMS database'; exit 2; }
schema=$(mktemp)
trap 'rm -f "$schema"' EXIT
docker exec "$APP" cat database/sql/fingerprint_inventory_reports.sql > "$schema"
echo "9e01c5f3d5f8ae423c98bcb6afdcfc1468737d577350088636d31007810ec8b0  $schema" | sha256sum --check -
echo "Provisioning comparison table in $database"
docker exec -i "$SQL_CONTAINER" sh -ec '
    tool=/opt/mssql-tools18/bin/sqlcmd
    if [ ! -x "$tool" ]; then tool=/opt/mssql-tools/bin/sqlcmd; fi
    if [ ! -x "$tool" ] || [ -z "${MSSQL_SA_PASSWORD:-}" ]; then
        echo "Run database/sql/fingerprint_inventory_reports.sql with the DBA account." >&2
        exit 3
    fi
    SQLCMDPASSWORD="$MSSQL_SA_PASSWORD" "$tool" -S localhost -U sa -C -b -d "$1"
' sh "$database" < "$schema"
docker exec -i "$APP" php -d memory_limit=512M ops/archive-preview.php import < inventory.enc
