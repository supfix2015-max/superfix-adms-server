<?php

namespace App\Support;

/**
 * The one place that decides where a page sits in the menu, and which pages the dashboard offers as shortcuts.
 * Ordered by how often a page is needed: daily work first, reference data and technical pages last.
 */
final class AdminMenu
{
    /** @return list<array> groups; a group without children is a direct link */
    public static function groups(): array
    {
        $at2 = strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0;
        $directory = fn (string $label, string $icon, string $section) => ['label' => $label, 'icon' => $icon, 'route' => route('admin.directory.index', ['section' => $section]), 'matches' => ['admin.directory.index'], 'section' => $section];
        $source = fn (string $label, string $icon, string $tab) => ['label' => $label, 'icon' => $icon, 'route' => route('admin.legacy.index', ['tab' => $tab]), 'matches' => ['admin.legacy.index'], 'tab' => $tab];
        $report = fn (string $label, string $icon, string $report) => ['label' => $label, 'icon' => $icon, 'route' => route('admin.attendance-reports.show', ['report' => $report]), 'matches' => ['admin.attendance-reports.show'], 'report' => $report];
        $page = fn (string $label, string $icon, string $name, array $also = [], ?string $count = null) => ['label' => $label, 'icon' => $icon, 'route' => route($name), 'matches' => [$name, ...$also], 'count' => $count];

        $groups = [
            ['id' => 'home', 'count' => null] + $page('Dashboard', 'bi-speedometer2', 'admin.dashboard'),
            ['id' => 'attendance', 'label' => 'Attendance', 'icon' => 'bi-calendar2-check', 'children' => [
                $page('Live Attendance', 'bi-activity', 'admin.attendance.index'),
                $source('All Transactions', 'bi-list-check', 'attendance'),
                ['label' => 'Reports', 'icon' => 'bi-bar-chart', 'children' => [
                    $report('Daily', 'bi-calendar-day', 'daily'),
                    $report('Monthly', 'bi-calendar-month', 'monthly'),
                    $report('Summary', 'bi-clipboard-data', 'summary'),
                    $report('First & Last', 'bi-stopwatch', 'first-last'),
                    $report('First In / Last Out', 'bi-box-arrow-in-right', 'first-in-last-out'),
                    $report('Multi In / Out', 'bi-arrow-left-right', 'multi-in-out'),
                ]],
            ]],
            ['id' => 'employees', 'label' => 'Employees', 'icon' => 'bi-people', 'children' => array_values(array_filter([
                $directory('Employee Directory', 'bi-person-vcard', 'employee'),
                $at2 ? $page('Registration Requests', 'bi-person-plus', 'admin.employees.device-registration', [], 'registrations') : null,
                $page('Missing Credentials', 'bi-person-exclamation', 'admin.credentials.no-credential'),
                $page('Credentials', 'bi-key', 'admin.credentials.index'),
                $page('ADMS Employees', 'bi-person-gear', 'admin.employees.index', ['admin.employees.create', 'admin.employees.show', 'admin.employees.edit']),
                ['label' => 'Schedules & Leave', 'icon' => 'bi-calendar-week', 'children' => [
                    $directory('Shifts', 'bi-clock', 'shift'),
                    $directory('Timetables', 'bi-clock-history', 'timetable'),
                    $directory('Employee Schedules', 'bi-calendar2-week', 'employee-schedule'),
                    $directory('Department Schedules', 'bi-calendar-range', 'department-schedule'),
                    $directory('Temporary Schedules', 'bi-calendar-plus', 'temporary-schedule'),
                    $directory('Employee Leave', 'bi-person-dash', 'employee-leave'),
                    $directory('Holidays', 'bi-calendar-event', 'holiday'),
                ]],
                ['label' => 'Organization', 'icon' => 'bi-diagram-3', 'children' => [
                    $directory('Departments', 'bi-building', 'department'),
                    $directory('Areas', 'bi-geo-alt', 'area'),
                    $directory('Positions', 'bi-briefcase', 'position'),
                ]],
            ]))],
            ['id' => 'fingerprints', 'label' => 'Fingerprints', 'icon' => 'bi-fingerprint', 'children' => array_values(array_filter([
                $at2 ? $page('Enroll & Distribute', 'bi-person-check', 'admin.biometrics.enrollment') : null,
                $at2 ? $page('Sync All Devices', 'bi-arrow-left-right', 'admin.biometrics.sync') : null,
                $at2 ? $page('New Fingerprints', 'bi-inbox', 'admin.biometrics.new', [], 'fingerprints') : null,
                $at2 ? ['label' => 'Delivery Status', 'icon' => 'bi-arrow-repeat', 'route' => route('admin.biometrics.review', ['tab' => 'sync']), 'matches' => ['admin.biometrics.review'], 'query' => 'sync'] : null,
                $at2 ? $page('Approval Center', 'bi-clipboard-check', 'admin.biometrics.approvals') : null,
                ['label' => 'Fingerprint Review', 'icon' => 'bi-search', 'route' => route('admin.biometrics.review'), 'matches' => ['admin.biometrics.review'], 'query' => null],
                $at2 ? ['label' => 'Compare Branches', 'icon' => 'bi-grid-3x3', 'children' => [
                    $page('Saved Comparison', 'bi-table', 'admin.biometrics.report'),
                    $page('Branch Inventory', 'bi-grid-3x3-gap', 'admin.biometrics.inventory'),
                ]] : null,
            ]))],
            ['id' => 'devices', 'label' => 'Devices', 'icon' => 'bi-hdd-network', 'children' => array_values(array_filter([
                $at2 ? $page('Device Management', 'bi-hdd-stack', 'admin.biometrics.devices', [], 'devices') : null,
                $page('Connectivity', 'bi-broadcast', 'admin.device-connectivity.index'),
                $page('Employees on a Device', 'bi-people', 'admin.devices.roster-preview'),
                $page('Command Center', 'bi-list-task', 'admin.commands.index', ['admin.commands.show']),
                $page('New Command', 'bi-send', 'admin.commands.create'),
                ['label' => 'Setup', 'icon' => 'bi-tools', 'children' => [
                    $page('Settings, Data Transfer & Licenses', 'bi-sliders', 'admin.devices.index', ['admin.devices.show', 'admin.devices.edit']),
                    $page('Register Device', 'bi-plus-square', 'admin.devices.create'),
                    $source('Original Device Registry', 'bi-database', 'devices'),
                ]],
            ]))],
        ];
        // The ZenHR connector belongs to AT2 only; never show it in AT1.
        if (config('zenhr.enabled', false) && $at2) {
            $groups[] = ['id' => 'zenhr'] + $page('ZenHR', 'bi-cloud-check', 'admin.zenhr.index', ['admin.zenhr.*'], 'zenhr');
        }
        $groups[] = ['id' => 'system', 'label' => 'System', 'icon' => 'bi-gear', 'children' => array_values(array_filter([
            $page('System Status', 'bi-shield-check', 'admin.biocloud.system'),
            $page('Request Logs', 'bi-journal-code', 'admin.logs.index'),
            ['label' => 'Original Database', 'icon' => 'bi-database', 'children' => array_values(array_filter([
                config('legacy_attendance.browser_enabled', false) ? $page('Overview', 'bi-pie-chart', 'admin.overview') : null,
                $source('Employees', 'bi-people', 'employees'),
                $source('Template Metadata', 'bi-fingerprint', 'templates'),
            ]))],
        ]))];

        return $groups;
    }

    public static function active(array $node): bool
    {
        if (isset($node['children'])) {
            return array_filter($node['children'], self::active(...)) !== [];
        }
        if (empty($node['matches']) || ! request()->routeIs(...$node['matches'])) {
            return false;
        }
        if (array_key_exists('query', $node) && $node['query'] !== request()->query('tab')) {
            return $node['query'] === null && request()->query('tab') !== 'sync';
        }

        return match (true) {
            isset($node['tab']) => request()->query('tab', 'employees') === $node['tab'],
            isset($node['section']) => request()->route('section') === $node['section'],
            isset($node['report']) => request()->route('report') === $node['report'],
            default => true,
        };
    }

    /** Pages used every day, for the dashboard. Labels say what a person wants to do. */
    public static function shortcuts(): array
    {
        $at2 = strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0;

        return array_values(array_filter([
            $at2 ? ['label' => 'Enroll a fingerprint', 'text' => 'Register and send to branches', 'icon' => 'bi-fingerprint', 'route' => route('admin.biometrics.enrollment')] : null,
            $at2 ? ['label' => 'Sync all devices', 'text' => 'Missing fingerprints per device', 'icon' => 'bi-arrow-left-right', 'route' => route('admin.biometrics.sync')] : null,
            ['label' => 'Live attendance', 'text' => 'Punches as they arrive', 'icon' => 'bi-activity', 'route' => route('admin.attendance.index')],
            ['label' => 'Daily report', 'text' => 'Who came, and when', 'icon' => 'bi-calendar-day', 'route' => route('admin.attendance-reports.show', ['report' => 'daily'])],
            ['label' => 'Monthly report', 'text' => 'Totals for a month', 'icon' => 'bi-calendar-month', 'route' => route('admin.attendance-reports.show', ['report' => 'monthly'])],
            ['label' => 'Employees', 'text' => 'Search the directory', 'icon' => 'bi-person-vcard', 'route' => route('admin.directory.index', ['section' => 'employee'])],
            ['label' => 'Employees on a device', 'text' => 'Read a terminal\'s list', 'icon' => 'bi-people', 'route' => route('admin.devices.roster-preview')],
            $at2 ? ['label' => 'Device management', 'text' => 'Approve, pause, check', 'icon' => 'bi-hdd-stack', 'route' => route('admin.biometrics.devices')] : null,
            $at2 && config('zenhr.enabled', false) ? ['label' => 'ZenHR delivery', 'text' => 'Waiting and refused punches', 'icon' => 'bi-cloud-check', 'route' => route('admin.zenhr.index')] : null,
        ]));
    }
}
