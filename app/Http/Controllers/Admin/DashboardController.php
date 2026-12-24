<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\LegacyDashboardService;
use App\Services\OperationsDashboard;
use App\Repositories\AttendanceLogRepository;
use App\Repositories\DeviceRepository;
use App\Repositories\EmployeeRepository;

class DashboardController extends Controller
{
    public function __construct(
        protected DeviceRepository $deviceRepo,
        protected AttendanceLogRepository $attendanceRepo,
        protected EmployeeRepository $employeeRepo
    ) {}

    /** Totals of the original database since the beginning. */
    public function overview()
    {
        abort_unless(config('legacy_attendance.browser_enabled', false), 404);

        return view('admin.dashboard_sql', app(LegacyDashboardService::class)->overview());
    }

    public function fingerprints()
    {
        abort_unless(strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0, 404);

        return response()->view(request()->header('X-Fingerprint-Inbox') === '1' ? 'admin.biometrics.new-fingerprints' : 'admin.biometrics.new')
            ->header('Cache-Control', 'private, no-store');
    }

    public function index()
    {
        if (request()->header('X-Fingerprint-Inbox') === '1') {
            abort_unless(strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0, 404);
            return response()->view('admin.biometrics.new-fingerprints')
                ->header('Cache-Control', 'private, no-store');
        }

        if (config('legacy_attendance.browser_enabled', false)) {
            // The page asks for its own content again every minute, without the frame around it.
            return response()->view(request()->header('X-Dashboard') === '1' ? 'admin.partials.dashboard-live' : 'admin.home',
                ['d' => app(OperationsDashboard::class)->data()])->header('Cache-Control', 'private, no-store');
        }

        $deviceStats = $this->deviceRepo->getStatistics();
        $attendanceStats = $this->attendanceRepo->getStatistics();
        $employeeStats = $this->employeeRepo->getStatistics();

        $recentDevices = $this->deviceRepo->recentDevices();
        $recentLogs = $this->attendanceRepo->recentLogs();
        $unmatched = $this->attendanceRepo->getUnmatchedLogs()->count();

        return view('admin.dashboard', compact(
            'deviceStats',
            'attendanceStats',
            'employeeStats',
            'recentDevices',
            'recentLogs',
            'unmatched'
        ));
    }
}
