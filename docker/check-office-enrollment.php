<?php

use App\Models\Device;
use App\Services\AttendancePush\SetupEvidence;
use App\Services\EmployeeEnrollment;
use App\Services\TerminalRegistry;
use Illuminate\Contracts\Console\Kernel;

// CLI only. No queue writes, raw request data, device secrets or templates.
if (PHP_SAPI !== 'cli') exit(1);
try {
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $serial = 'BZD5261200843';
    $device = Device::query()->where('serial_number', $serial)->sole();
    $service = $app->make(EmployeeEnrollment::class);
    $gates = [
        'enrollment_table' => $service->ready(),
        'dispatch_enabled' => (bool)config('zkteco.enrollment_dispatch', false),
        'serial_listed' => in_array($serial, config('zkteco.enrollment_serials', []), true),
        'registry_enrollment' => TerminalRegistry::allows($serial, 'enrollment'),
        'device_active' => $device->status === Device::STATUS_ACTIVE,
    ];
    $eligible = !in_array(false, $gates, true);
    $gates['verified_poll_last_180s'] = $eligible ? $service->online($device) : null;
    echo json_encode(['observations'=>SetupEvidence::report($device->raw_config ?? [], time()),
        'office_enrollment_prerequisites'=>$gates,
        'registry_sync_out'=>TerminalRegistry::allows($serial, 'sync_out')], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    exit($eligible && $gates['verified_poll_last_180s'] ? 0 : 2);
} catch (Throwable) {
    fwrite(STDERR, "Cannot check office terminal. Verify the Laravel runtime, database and unique office registration.\n");
    exit(1);
}
