<?php

$allowedSerials = array_filter(array_map(
    static fn (string $serial): string => trim($serial),
    explode(',', (string) env('ZKTECO_ALLOWED_SERIALS', ''))
));

$allowedIps = array_filter(array_map(
    static fn (string $ip): string => trim($ip),
    explode(',', (string) env('ZKTECO_ALLOWED_IPS', ''))
));

$deviceEndpoints = [];

foreach (preg_split('/[,\r\n]+/', (string) env('ZKTECO_DEVICE_ENDPOINTS', '')) as $mapping) {
    $mapping = trim($mapping);

    if ($mapping === '' || ! str_contains($mapping, '=')) {
        continue;
    }

    [$serialNumber, $endpoint] = array_map('trim', explode('=', $mapping, 2));

    if ($serialNumber === '' || $endpoint === '') {
        continue;
    }

    $ipAddress = $endpoint;
    $port = null;

    if (str_contains($endpoint, ':')) {
        $separator = strrpos($endpoint, ':');
        $candidatePort = substr($endpoint, $separator + 1);

        if ($candidatePort !== false && ctype_digit($candidatePort)) {
            $ipAddress = substr($endpoint, 0, $separator);
            $port = (int) $candidatePort;
        }
    }

    if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
        continue;
    }

    $deviceEndpoints[$serialNumber] = array_filter([
        'ip_address' => $ipAddress,
        'port' => $port,
    ], static fn ($value): bool => $value !== null);
}

// Optional per-terminal source IP binding for legacy HTTP deployments. Use
// independently verified source addresses (never the shared reverse proxy IP).
$fingerprintTrustedSources = [];
foreach (preg_split('/[,;\r\n]+/', (string) env('ZKTECO_FINGERPRINT_TRUSTED_SOURCES', '')) as $mapping) {
    [$sn, $ip] = array_pad(array_map('trim', explode('=', $mapping, 2)), 2, '');
    if ($sn !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
        $fingerprintTrustedSources[$sn] = $ip;
    }
}

return [
    'employee_registration_auto' => filter_var(env('ZKTECO_EMPLOYEE_REGISTRATION_AUTO', false), FILTER_VALIDATE_BOOLEAN),
    // Compatibility exception, NOT device authentication. Explicit serials only, off by default.
    'enrollment_dispatch' => filter_var(env('ZKTECO_ENROLLMENT_DISPATCH', false), FILTER_VALIDATE_BOOLEAN),
    'enrollment_serials' => array_values(array_filter(array_map('trim',explode(',',(string)env('ZKTECO_ENROLLMENT_SERIALS',''))))),
    // Lets listed terminals without HTTPS show the enrollment prompt. It never opens fingerprint distribution.
    'enrollment_http' => filter_var(env('ZKTECO_ENROLLMENT_HTTP', false), FILTER_VALIDATE_BOOLEAN),
    'fingerprint_review_serial_only' => filter_var(env('ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY', false), FILTER_VALIDATE_BOOLEAN),
    'fingerprint_review_serial_only_serials' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZKTECO_FINGERPRINT_REVIEW_SERIAL_ONLY_SERIALS', ''))))),
    'fingerprint_review_dispatch' => filter_var(env('ZKTECO_FINGERPRINT_REVIEW_DISPATCH', false), FILTER_VALIDATE_BOOLEAN),
    'fingerprint_review_trusted_sources' => $fingerprintTrustedSources,
    // Plain-HTTP fingerprint path (App\Services\FingerprintHttpChannel): off, probe (read-only) or deliver.
    // Exact serials only. NOT_BEFORE is UTC "YYYY-MM-DD HH:MM:SS"; without it nothing is delivered,
    // so switching to deliver can never release approvals that were already waiting.
    'fingerprint_http_mode' => (string) env('ZKTECO_FINGERPRINT_HTTP_MODE', 'off'),
    'fingerprint_http_serials' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZKTECO_FINGERPRINT_HTTP_SERIALS', ''))))),
    'fingerprint_http_not_before' => (string) env('ZKTECO_FINGERPRINT_HTTP_NOT_BEFORE', ''),
    // roster: absence is proven from the complete user list and the reported counts, which need a punch.
    // direct: the terminal is asked about one number, after its address answered for a known fingerprint.
    'fingerprint_http_proof' => (string) env('ZKTECO_FINGERPRINT_HTTP_PROOF', 'roster'),
    'fingerprint_http_ip_stable_minutes' => (int) env('ZKTECO_FINGERPRINT_HTTP_IP_STABLE_MINUTES', 10),
    // Registry telemetry only. Never use these addresses to authorize commands.
    'registry_proxies' => array_values(array_filter(array_map('trim',explode(',',(string)env('ZKTECO_REGISTRY_PROXIES',''))),
        static fn ($ip)=>filter_var($ip,FILTER_VALIDATE_IP)!==false)),
    'fingerprint_review_trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZKTECO_FINGERPRINT_TRUSTED_PROXIES', ''))))),
    'auto_register_devices' => env('ZKTECO_AUTO_REGISTER_DEVICES', false),
    'require_token' => env('ZKTECO_REQUIRE_TOKEN', true),
    'token_query_key' => env('ZKTECO_TOKEN_QUERY_KEY', 'token'),
    'allowed_serial_numbers' => array_values($allowedSerials),
    'allowed_ips' => array_values($allowedIps),
    'device_endpoints' => $deviceEndpoints,
    'default_device_port' => (int) env('ZKTECO_DEFAULT_DEVICE_PORT', 8000),

    // Key of the read-only /api/monitor/devices used by n8n; under 32 characters keeps it off.
    'monitor_key' => env('ZKTECO_MONITOR_KEY', ''),
    'heartbeat_ttl_minutes' => (int) env('ZKTECO_HEARTBEAT_TTL_MINUTES', 5),
    'command_retry_after_seconds' => (int) env('ZKTECO_COMMAND_RETRY_AFTER_SECONDS', 30),
    'command_max_retries' => (int) env('ZKTECO_COMMAND_MAX_RETRIES', 3),
    'dispatch_commands' => env('ZKTECO_DISPATCH_COMMANDS', ! in_array(env('APP_ENV', 'production'), ['staging', 'testing'], true)),
    // Require per-device token before sending commands/reconciling callbacks,
    // even when a legacy terminal is temporarily allowed to upload attendance
    // by historical serial alone (HTTP is unencrypted).
    'command_require_token' => filter_var(env('ZKTECO_COMMAND_REQUIRE_TOKEN', true), FILTER_VALIDATE_BOOLEAN),
    // Automatic SET OPTION TimeZone / DateTime requires authenticated
    // /iclock/getrequest polls; never available for serial-only HTTP clients.
    'auto_time_sync_enabled' => filter_var(env('ZKTECO_AUTO_TIME_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'auto_time_sync_interval_hours' => max(1, (int) env('ZKTECO_AUTO_TIME_SYNC_INTERVAL_HOURS', 24)),
    // Time-only exception for pre-token ADMS devices on HTTP.
    // Opt in to specific pilot serials. NEVER grants access to queued
    // biometric, reboot, deletion, enrollment or other commands.
    'legacy_time_only_enabled' => filter_var(env('ZKTECO_LEGACY_TIME_ONLY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Opt-in all existing original dbo.Device serials plus the registered
    // office UA300, rather than a manually maintained comma-separated list.
    // This is NOT a blanket authorization for unknown devices.
    'legacy_time_only_all_registered' => filter_var(env('ZKTECO_LEGACY_TIME_ONLY_ALL_REGISTERED', false), FILTER_VALIDATE_BOOLEAN),
    'legacy_time_only_serials' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZKTECO_LEGACY_TIME_ONLY_SERIALS', ''))))),
    'legacy_time_only_interval_seconds' => max(60, (int) env('ZKTECO_LEGACY_TIME_ONLY_INTERVAL_SECONDS', 300)),
    // Deliberate ONE-device retrospective ATTLOG query. Never a full fleet
    // command, and never transmits template/user-delete/reboot commands.
    'attlog_backfill_enabled' => filter_var(env('ZKTECO_ATTLOG_BACKFILL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Opt in to all pre-registered dbo.Device terminals; unknown and office-only devices stay blocked.
    'attlog_backfill_all_registered' => filter_var(env('ZKTECO_ATTLOG_BACKFILL_ALL_REGISTERED', false), FILTER_VALIDATE_BOOLEAN),
    'attlog_backfill_serial' => trim((string) env('ZKTECO_ATTLOG_BACKFILL_SERIAL', '')),
    'attlog_backfill_start' => trim((string) env('ZKTECO_ATTLOG_BACKFILL_START', '')),
    'attlog_backfill_end' => trim((string) env('ZKTECO_ATTLOG_BACKFILL_END', '')),
    // Keep historical punches from before the known device-clock repair
    // in adms.attendance_logs for review instead of silently inserting
    // shifted timestamps into dbo.Attendance.
    'attlog_backfill_review_before' => trim((string) env('ZKTECO_ATTLOG_BACKFILL_REVIEW_BEFORE', '')),


    'auto_pull_employees_on_contact' => env('ZKTECO_AUTO_PULL_EMPLOYEES_ON_CONTACT', false),
    'auto_pull_employees_cooldown_minutes' => (int) env('ZKTECO_AUTO_PULL_EMPLOYEES_COOLDOWN_MINUTES', 15),
    'auto_cleanup_legacy_users' => env('ZKTECO_AUTO_CLEANUP_LEGACY_USERS', false),
    'system_timezone' => env('ZKTECO_SYSTEM_TIMEZONE'),
    'device_timezone' => env('ZKTECO_DEVICE_TIMEZONE', env('APP_TIMEZONE', 'UTC')),
    'option_timezone' => env('ZKTECO_OPTION_TIMEZONE'),
    // Some ZKTeco PUSH firmwares honor SyncTime during options handshake;
    // set to 3600 for hourly clock sync only after testing device firmware.
    'option_sync_time_seconds' => max(0, (int) env('ZKTECO_OPTION_SYNC_TIME_SECONDS', 0)),
    'option_stamp' => (string) env('ZKTECO_OPTION_STAMP', '9999'),
    'option_op_stamp' => (string) env('ZKTECO_OPTION_OPSTAMP', '9999'),
    'option_error_delay' => (string) env('ZKTECO_OPTION_ERROR_DELAY', '60'),
    'option_delay' => (string) env('ZKTECO_OPTION_DELAY', '30'),
    'option_res_log_day' => (string) env('ZKTECO_OPTION_RES_LOG_DAY', '18250'),
    'option_res_log_del_count' => (string) env('ZKTECO_OPTION_RES_LOG_DEL_COUNT', '10000'),
    'option_res_log_count' => (string) env('ZKTECO_OPTION_RES_LOG_COUNT', '50000'),
    'option_trans_times' => env('ZKTECO_OPTION_TRANS_TIMES', '00:00;14:05'),
    'option_trans_interval' => (string) env('ZKTECO_OPTION_TRANS_INTERVAL', '1'),
    'option_trans_flag' => env('ZKTECO_OPTION_TRANS_FLAG', 'TransData AttLog OpLog AttPhoto EnrollUser ChgUser EnrollFP ChgFP FPImag FACE UserPic'),
    'option_realtime' => env('ZKTECO_OPTION_REALTIME', true),
    'option_encrypt' => env('ZKTECO_OPTION_ENCRYPT', false),
    'face_enrollment_type' => (int) env('ZKTECO_FACE_ENROLLMENT_TYPE', 2),
    'delete_employee_commands' => array_values(array_filter([
        env('ZKTECO_DELETE_EMPLOYEE_USERINFO_COMMAND', 'DATA DELETE USERINFO PIN={pin}'),
        env('ZKTECO_DELETE_EMPLOYEE_FINGERPRINT_COMMAND', 'DATA DELETE FINGERTMP PIN={pin}'),
        env('ZKTECO_DELETE_EMPLOYEE_FACE_COMMAND', 'DATA DELETE FACE PIN={pin}'),
        env('ZKTECO_DELETE_EMPLOYEE_PHOTO_COMMAND', 'DATA DELETE USERPIC PIN={pin}'),
    ], static fn ($value): bool => is_string($value) && trim($value) !== '')),

    'webhook' => [
        'url' => env('ZKTECO_WEBHOOK_URL'),
        'secret' => env('ZKTECO_WEBHOOK_SECRET'),
        'timeout' => (int) env('ZKTECO_WEBHOOK_TIMEOUT', 5),
    ],
];
