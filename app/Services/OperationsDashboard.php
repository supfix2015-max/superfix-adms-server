<?php

namespace App\Services;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Today across all branches. Read only. Every part is loaded on its own: one unavailable source
 * leaves its own card empty and never the whole page.
 */
final class OperationsDashboard
{
    private const ZONE = 'Asia/Dubai';
    /** Punches are numbered in order of arrival; everything of the last week is among the newest ones. */
    private const RECENT = 50000;

    public function data(): array
    {
        return Cache::store('file')->remember('operations-dashboard-v1', 20, function (): array {
            $d = ['at' => CarbonImmutable::now(self::ZONE), 'today' => $this->part($this->today(...)), 'trend' => $this->part($this->trend(...)),
                'latest' => $this->part($this->latest(...)), 'zenhr' => $this->part($this->zenhr(...))];
            $d['branches'] = $this->part(fn () => $this->branches($d['today']['devices'] ?? []));
            $d['attention'] = $this->attention($d);

            return $d;
        });
    }

    /** For the numbers in the menu. Computed at most once a minute, whatever page is opened. */
    public static function counts(): array
    {
        try {
            return Cache::store('file')->remember('admin-menu-counts-v1', 60, fn () => array_filter([
                'registrations' => (int) (self::quiet(fn () => app(DeviceEmployeeRegistrationService::class)->ready()
                    ? app(DeviceEmployeeRegistrationService::class)->rows()->whereIn('state', ['pending', 'duplicate'])->count() : 0)),
                'fingerprints' => (int) Cache::store('file')->remember('admin-fingerprint-count-v1', 300, fn () => self::quiet(fn () => app(NewFingerprintInbox::class)->count()) ?? 0),
                'devices' => (int) (self::quiet(fn () => TerminalRegistry::ready() ? TerminalRegistry::rows()->where('state', 'pending')->count() : 0)),
                'zenhr' => (int) (self::quiet(fn () => config('zenhr.enabled', false) ? DB::connection('sqlsrv')->table('adms.zenhr_attendance_outbox')->whereIn('delivery_state', ['failed', 'unknown'])->count() : 0)),
            ]));
        } catch (\Throwable) {
            return [];
        }
    }

    private static function quiet(callable $f): mixed
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            logger()->warning('Dashboard part unavailable', ['exception' => $e::class]);

            return null;
        }
    }

    private function part(callable $f): mixed
    {
        return self::quiet($f);
    }

    private function punches()
    {
        $db = DB::connection('legacy_sqlsrv');

        return $db->table('dbo.Attendance')->where('Id', '>', max(0, (int) $db->table('dbo.Attendance')->max('Id') - self::RECENT));
    }

    private function today(): array
    {
        $day = CarbonImmutable::now(self::ZONE)->startOfDay();
        $q = fn () => $this->punches()->where('VerifyTime', '>=', $day->format('Y-m-d H:i:s'))->where('VerifyTime', '<', $day->addDay()->format('Y-m-d H:i:s'));
        $all = $q()->selectRaw("COUNT(*) AS n, COUNT(DISTINCT BadgeNumber) AS people, COALESCE(SUM(CASE WHEN Status='Check-In' THEN 1 ELSE 0 END),0) AS ins, COALESCE(SUM(CASE WHEN Status='Check-Out' THEN 1 ELSE 0 END),0) AS outs, MAX(VerifyTime) AS last_at")->first();

        return ['punches' => (int) $all->n, 'people' => (int) $all->people, 'ins' => (int) $all->ins, 'outs' => (int) $all->outs,
            'last' => $all->last_at ? CarbonImmutable::parse($all->last_at, self::ZONE) : null,
            'devices' => $q()->groupBy('DeviceSerialNumber')->selectRaw('DeviceSerialNumber AS serial, COUNT(*) AS n, COUNT(DISTINCT BadgeNumber) AS people, MAX(VerifyTime) AS last_at')->get()
                ->mapWithKeys(fn ($r) => [trim((string) $r->serial) => ['punches' => (int) $r->n, 'people' => (int) $r->people, 'last' => CarbonImmutable::parse($r->last_at, self::ZONE)]])->all()];
    }

    /** The last seven days, today included and therefore still growing. */
    private function trend(): array
    {
        $from = CarbonImmutable::now(self::ZONE)->startOfDay()->subDays(6);
        $rows = $this->punches()->where('VerifyTime', '>=', $from->format('Y-m-d H:i:s'))->where('VerifyTime', '<', $from->addDays(7)->format('Y-m-d H:i:s'))
            ->groupByRaw('CONVERT(varchar(10), VerifyTime, 23)')->selectRaw('CONVERT(varchar(10), VerifyTime, 23) AS d, COUNT(*) AS n')->pluck('n', 'd');

        return array_map(fn (int $i) => ['day' => $from->addDays($i), 'punches' => (int) ($rows[$from->addDays($i)->toDateString()] ?? 0)], range(0, 6));
    }

    private function names(): array
    {
        $names = [];
        foreach (DB::connection('legacy_sqlsrv')->table('dbo.Device')->get(['DeviceSerialNumber', 'DeviceAliasName', 'DeviceName']) as $r) {
            $names[trim((string) $r->DeviceSerialNumber)] = trim((string) ($r->DeviceAliasName ?: $r->DeviceName));
        }

        return array_filter($names);
    }

    private function latest(): array
    {
        $rows = $this->punches()->orderByDesc('Id')->limit(8)->get(['BadgeNumber', 'VerifyTime', 'Status', 'DeviceSerialNumber']);
        $people = ZenHrDeliveryStatus::names($rows->pluck('BadgeNumber')->map(fn ($b) => (string) $b)->unique()->values()->all());
        $names = $this->names();

        return $rows->map(fn ($r) => ['badge' => (string) $r->BadgeNumber, 'name' => ($people[(string) $r->BadgeNumber] ?? '') ?: null, 'at' => CarbonImmutable::parse($r->VerifyTime, self::ZONE),
            'status' => (string) $r->Status, 'branch' => $names[trim((string) $r->DeviceSerialNumber)] ?? trim((string) $r->DeviceSerialNumber)])->all();
    }

    /** Terminals that contacted the server within the last month; older ones were replaced. */
    private function branches(array $today): array
    {
        $names = $this->part($this->names(...)) ?? [];
        $rows = [];
        foreach (Device::query()->get(['id', 'name', 'serial_number', 'status', 'last_seen', 'last_heartbeat']) as $d) {
            $seen = $d->last_seen ?? $d->last_heartbeat;
            if (! $seen || $seen->lt(now()->subDays(30))) {
                continue;
            }
            $serial = (string) $d->serial_number;
            $rows[] = ['serial' => $serial, 'name' => $names[$serial] ?? ($d->name ?: $serial), 'online' => $d->isOnline(), 'office' => $serial === EmployeeEnrollment::OFFICE_SERIAL,
                'seen' => CarbonImmutable::parse($seen)->setTimezone(self::ZONE), 'punches' => $today[$serial]['punches'] ?? 0, 'people' => $today[$serial]['people'] ?? 0, 'last' => $today[$serial]['last'] ?? null];
        }
        usort($rows, fn ($a, $b) => [$a['online'], $a['office'], $a['name']] <=> [$b['online'], $b['office'], $b['name']]);

        return $rows;
    }

    private function zenhr(): ?array
    {
        return config('zenhr.enabled', false) && app(ZenHrAttendanceOutbox::class)->isProvisioned() ? app(ZenHrDeliveryStatus::class)->overview() : null;
    }

    /** @return list<array{level:string,icon:string,title:string,text:string,route:string}> only what a person can act on, worst first */
    private function attention(array $d): array
    {
        $out = [];
        $add = function (string $level, string $icon, string $title, string $text, string $route) use (&$out): void {
            $out[] = compact('level', 'icon', 'title', 'text', 'route');
        };
        $n = fn (int $n, string $one, ?string $many = null) => number_format($n).' '.($n === 1 ? $one : $many ?? $one.'s');

        $off = array_filter($d['branches'] ?? [], fn ($b) => ! $b['online']);
        if ($off) {
            $add('danger', 'bi-wifi-off', $n(count($off), 'terminal').' offline', implode(', ', array_map(fn ($b) => $b['name'].' since '.$b['seen']->format($b['seen']->isToday() ? 'H:i' : 'd M H:i'), array_slice($off, 0, 4))).(count($off) > 4 ? ' and '.(count($off) - 4).' more' : ''), route('admin.device-connectivity.index'));
        }
        if ($z = $d['zenhr']) {
            $page = route('admin.zenhr.index');
            match ($z['state']) {
                'stopped' => $add('danger', 'bi-cloud-slash', 'ZenHR delivery is not running', 'No sign of the sending process since '.($z['worker_at']?->setTimezone(self::ZONE)->format('d M H:i') ?? 'the start').'. Punches are kept.', $page),
                'off' => $add('warning', 'bi-cloud-slash', 'ZenHR delivery is switched off', 'Punches are collected and wait.', $page),
                'waiting' => $add('warning', 'bi-hourglass-split', 'ZenHR is not accepting punches', $z['why'].'. Next try in about '.max(1, (int) ceil($z['wait'] / 60)).' min. Nothing is lost.', $page),
                default => null,
            };
            if ($z['refused']) {
                $add('warning', 'bi-x-octagon', $n($z['refused'], 'punch', 'punches').' refused by ZenHR', 'Tried again once a day. The reason is on the ZenHR page.', $page.'#attention');
            }
            if ($z['unmatched']) {
                $first = array_map(fn ($u) => $u['badge'].($u['name'] ? ' '.$u['name'] : ''), array_slice($z['unmatched'], 0, 3));
                $add('warning', 'bi-person-x', $n(count($z['unmatched']), 'employee number').' missing in ZenHR', implode(', ', $first).(count($z['unmatched']) > 3 ? ' and '.(count($z['unmatched']) - 3).' more' : '').' · '.$n(array_sum(array_column($z['unmatched'], 'punches')), 'punch', 'punches').' waiting', $page.'#attention');
            }
            if ($z['uncertain']) {
                $add('info', 'bi-question-circle', $n($z['uncertain'], 'punch', 'punches').' being checked with ZenHR', 'No confirmation arrived. The system asks ZenHR and settles them by itself.', $page.'#attention');
            }
        }
        $c = self::counts();
        if ($c['devices'] ?? 0) {
            $add('warning', 'bi-hdd-network', $n($c['devices'], 'device').' waiting for approval', 'A new terminal contacted the server.', route('admin.biometrics.devices', ['filter' => 'pending']));
        }
        if ($c['registrations'] ?? 0) {
            $add('info', 'bi-person-plus', $n($c['registrations'], 'employee registration').' to review', 'People added on a terminal who are not in the directory.', route('admin.employees.device-registration', ['state' => 'pending']));
        }
        if ($c['fingerprints'] ?? 0) {
            $add('info', 'bi-fingerprint', $n($c['fingerprints'], 'new fingerprint').' to review', 'Received from branches, not yet approved.', route('admin.biometrics.new'));
        }

        return $out;
    }
}
