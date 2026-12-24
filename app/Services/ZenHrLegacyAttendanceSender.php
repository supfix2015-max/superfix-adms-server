<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Manual-only pilot of the old BioWeb ZenHR bulk integration.
 *
 * Confirmed by inspection of user-supplied CustomizedService.dll:
 * - BadgeNumber == ZenHR employment_number => ZenHR employee.id
 * - request_type == int.Parse(dbo.Attendance.StatusId) on the original server
 *   but migrated SQL has nullable StatusId; map Check-In/Check-Out Status instead
 * - request_time matches old BioWeb local VerifyTime (legacy TimezoneOffset empty).
 *   Live observed +0400 caused a four-hour earlier time in ZenHR UI.
 * - attendance_transaction_id == MySettings.AttendanceId
 * - added_by == 2; bulk batches up to 15; HTTP 202 means accepted
 *
 * Does not touch dbo.Attendance.Exported or legacy service settings.
 *
 * What happens to a batch that is not accepted is decided here, per punch, and never stops the others:
 * a refusal or an uncertain result goes to ZenHrDeliveryRecovery, and what certainly never left goes back to the queue.
 */
final class ZenHrLegacyAttendanceSender
{
    private const OUTBOX = 'adms.zenhr_attendance_outbox';
    public const MAX_LIMIT = 15;

    /** @var ?array{int,array<string,list<int>>} the list serves one cycle of the worker */
    private ?array $employees = null;

    /** @param bool $retry punches that were part of an unsuccessful attempt before; they travel one by one */
    public function preview(int $limit = 1, bool $retry = false): array
    {
        $this->assertRole();
        $branch = (int) config('zenhr.attendance_branch_id', 0);
        if ($branch !== 17787) {
            throw new RuntimeException('Unexpected ZenHR branch; expected verified Superfix Group 17787.');
        }

        $sendFrom = $this->minimumSendLocal();
        $waiting = fn () => DB::connection('sqlsrv')->table(self::OUTBOX)
            ->where('delivery_state', 'pending')
            // Source-of-truth policy: ADMS-staged-only punches must never reach ZenHR.
            ->where('source_kind', 'dbo')
            ->where('attempts', $retry ? '>' : '=', 0)
            // Filter before LIMIT so older pending rows cannot starve today's send.
            ->where('punched_at_local', '>=', $sendFrom);

        $employees = $this->employeeIds();
        $valid = [];
        $unmatched = 0;
        $invalidStatus = 0;
        $invalidTime = 0;
        $ambiguous = 0;

        // Numbers that ZenHR does not know wait outside the queue. However many they are, they never fill it.
        $known = [];
        $unknown = [];
        foreach ($waiting()->groupBy('badge_number')->selectRaw('badge_number, COUNT(*) AS n')->pluck('n', 'badge_number') as $badge => $n) {
            $ids = $employees[trim((string) $badge)] ?? [];
            if (count($ids) === 1) {
                $known[] = (string) $badge;
                continue;
            }
            $unknown[trim((string) $badge)] = $ids === [] ? 'missing' : 'ambiguous';
            $ids === [] ? $unmatched += (int) $n : $ambiguous += (int) $n;
        }
        if (! $retry) {
            ZenHrDeliveryStatus::remember($unknown);
        }
        $rows = $known === [] ? collect() : $waiting()
            ->where(function ($q) use ($known): void {
                foreach (array_chunk($known, 1000) as $some) {
                    $q->orWhereIn('badge_number', $some);
                }
            })
            ->orderBy('punched_at_local')
            ->orderBy('event_key')
            ->limit(5000)
            ->get([
                'event_key', 'source_kind', 'source_id', 'badge_number',
                'punched_at_local', 'direction', 'device_serial',
            ]);

        foreach ($rows as $r) {
            $badge = trim((string) $r->badge_number);
            $ids = $employees[$badge] ?? [];
            if (count($ids) !== 1) {
                continue;
            }

            $raw = $this->oldStatusId($r);
            if ($raw === null) {
                $invalidStatus++;
                continue;
            }

            $time = substr((string) $r->punched_at_local, 0, 19);
            if (ZenHrPunchIdentity::key($badge, $time) === null) {
                $invalidTime++;
                continue;
            }

            try {
                $requestTime = ZenHrLegacyRequestTime::fromSqlLocal($time);
            } catch (\Throwable $e) {
                $invalidTime++;
                continue;
            }

            $valid[] = [
                'event_key' => (string) $r->event_key,
                'employee_id' => (int) $ids[0],
                // SQL wall-clock time, no +0400: original BioWeb
                // TimezoneOffset setting is empty and ZenHR is Abu Dhabi.
                'request_time' => $requestTime,
                // Do not alternate; preserve StatusId or its exact Check-In/Out equivalent.
                'request_type' => $raw,
            ];
        }

        $count = max(1, min(self::MAX_LIMIT, $limit));
        return [
            'total_pending' => $rows->count() + $unmatched + $ambiguous,
            'eligible' => count($valid),
            'no_employee_mapping' => $unmatched,
            'ambiguous_employee' => $ambiguous,
            'missing_or_non_binary_legacy_status' => $invalidStatus,
            'invalid_local_time' => $invalidTime,
            'selected' => array_slice($valid, 0, $count),
            'scan_incomplete' => $rows->count() === 5000,
        ];
    }

    /**
     * Sends only selected events. Atomic state claim blocks simultaneous
     * sends by two workers. Unknown outcomes are NEVER blindly retried:
     * ZenHrDeliveryRecovery asks ZenHR first whether the punch is there.
     */
    public function send(array $selected): array
    {
        $this->assertRole();
        $sendFrom = $this->minimumSendLocal();

        if (! config('zenhr.attendance_post_enabled', false)) {
            throw new RuntimeException('ZENHR_ATTENDANCE_POST_ENABLED is false; no POST sent.');
        }
        $transaction = (int) config('zenhr.attendance_transaction_id', 0);
        if ($transaction <= 0) {
            throw new RuntimeException('Set old BioWeb MySettings.AttendanceId as ZENHR_ATTENDANCE_TRANSACTION_ID.');
        }
        if (count($selected) < 1 || count($selected) > self::MAX_LIMIT) {
            throw new RuntimeException('Send limit must be between 1 and '.self::MAX_LIMIT.'.');
        }

        $keys = [];
        $details = [];
        foreach ($selected as $r) {
            if (! is_array($r) || ! is_string($r['event_key'] ?? null)) {
                throw new RuntimeException('Invalid selected event.');
            }
            $requestTime = (string) ($r['request_time'] ?? '');
            if (ZenHrPunchIdentity::key((string) ($r['employee_id'] ?? ''), $requestTime) === null
                || $requestTime < $sendFrom) {
                throw new RuntimeException('Refusing ZenHR POST for invalid or pre-cutover attendance timestamp.');
            }
            $keys[] = $r['event_key'];
            $details[] = [
                'employee_id' => (int) $r['employee_id'],
                'request_time' => $requestTime,
                'request_type' => (int) $r['request_type'],
                'attendance_transaction_id' => $transaction,
                'added_by' => 2,
            ];
        }
        if (count(array_unique($keys)) !== count($keys)) {
            throw new RuntimeException('Duplicate event key in requested batch.');
        }

        // Everything that can fail without ZenHR having seen the punches comes before the claim.
        $endpoint = (string) config('zenhr.attendance_bulk_url');
        if ($endpoint !== 'https://aiapi.zenhr.com/api/v3/branches/17787/attendance_details/bulk_insert') {
            throw new RuntimeException('Unverified ZenHR bulk endpoint.');
        }
        $token = app(ZenHrOAuthService::class)->getUsableAccessToken();

        // Claim the entire batch atomically: zero POST if any row changed.
        $claimed = DB::connection('sqlsrv')->transaction(function () use ($keys, $sendFrom, $details): bool {
            $db = DB::connection('sqlsrv');
            $current = $db->table(self::OUTBOX)->whereIn('event_key', $keys)
                ->lockForUpdate()->get(['event_key', 'delivery_state', 'punched_at_local',
                    'source_kind', 'source_id', 'badge_number', 'device_serial', 'direction']);
            $submittedTimes = array_combine($keys, array_column($details, 'request_time'));
            if ($current->count() !== count($keys) ||
                $current->contains(fn ($r) => $r->delivery_state !== 'pending'
                    || (string) $r->source_kind !== 'dbo'
                    || substr((string) $r->punched_at_local, 0, 19) < $sendFrom
                    || ($submittedTimes[(string) $r->event_key] ?? '') !== substr((string) $r->punched_at_local, 0, 19))) {
                return false;
            }
            // Recheck the official row immediately before claiming for POST.
            // An orphaned/deleted row or a changed time/status must fail closed.
            $requestedTypes = array_combine($keys, array_column($details, 'request_type'));
            foreach ($current as $item) {
                $source = DB::connection('legacy_sqlsrv')->table('dbo.Attendance')
                    ->where('Id', (int) $item->source_id)
                    ->where('BadgeNumber', (string) $item->badge_number)
                    ->where('DeviceSerialNumber', (string) $item->device_serial)
                    ->where('VerifyTime', substr((string) $item->punched_at_local, 0, 19))
                    ->first(['StatusId', 'Status']);
                if ($source === null || ZenHrLegacyRequestType::fromFields($source->StatusId, $source->Status)
                    !== (int) ($requestedTypes[(string) $item->event_key] ?? -1)) {
                    return false;
                }
            }
            $affected = $db->table(self::OUTBOX)->whereIn('event_key', $keys)
                ->where('delivery_state', 'pending')->where('source_kind', 'dbo')->update([
                    'delivery_state' => 'inflight',
                    'last_attempt_at' => now('UTC')->format('Y-m-d H:i:s'),
                    'updated_at' => now('UTC')->format('Y-m-d H:i:s'),
                ]);
            return $affected === count($keys);
        }, 1);

        if (! $claimed) {
            throw new RuntimeException('Another process already claimed a punch; no POST sent.');
        }

        $status = null;
        $message = '';
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()
                ->timeout(30)->post($endpoint, ['attendance_details' => $details]);
            $status = $response->status();
            $message = $status === 202 ? '' : self::reason($response->json());
            [$state, $code, $counts] = self::outcome($status, count($keys));
        } catch (\Throwable $e) {
            [$state, $code, $counts] = self::unanswered($e->getMessage());
        }

        $now = now('UTC')->format('Y-m-d H:i:s');
        DB::connection('sqlsrv')->table(self::OUTBOX)->whereIn('event_key', $keys)
            ->where('delivery_state', 'inflight')->update([
                'delivery_state' => $state,
                'last_http_status' => $status,
                'last_error_code' => $code === null ? null : mb_substr(trim($code.' '.$message), 0, 80),
                'delivered_at' => $state === 'sent' ? $now : null,
                'updated_at' => $now,
            ] + ($counts ? ['attempts' => DB::raw('attempts + 1')] : []));

        // Never output vendor response JSON, credentials or employee names.
        return [
            'http_status' => $status,
            'accepted' => $state === 'sent',
            'submitted' => count($details),
            'outbox_state' => $state,
            'code' => $code,
        ];
    }

    /**
     * What an HTTP status says about the punches of a request.
     *
     * @return array{string,?string,bool} new state, code, whether it counts as an attempt of these punches
     */
    public static function outcome(int $status, int $count): array
    {
        return match (true) {
            $status === 202 => ['sent', null, true],
            // Not let in, or too many requests: nothing was looked at, so the punches are not the reason.
            in_array($status, [401, 403, 429], true) => ['pending', 'HTTP_'.$status, false],
            // Refused. One punch is then known to be the reason; in a batch it can be any of them.
            $status >= 400 && $status < 500 => [$count === 1 ? 'failed' : 'unknown', 'HTTP_'.$status, true],
            default => ['unknown', 'HTTP_'.$status, true],
        };
    }

    /** @return array{string,string,bool} */
    public static function unanswered(string $error): array
    {
        // No connection was ever made, so nothing can have arrived.
        return preg_match('/^cURL error (5|6|7|35)\b|\b(Connection|Resolving) timed out|SSL connection timeout/i', $error)
            ? ['pending', 'NO_CONNECTION', false]
            : ['unknown', 'NO_REPLY', true];
    }

    /** The first short text in a refusal, such as "request_type must be an integer". Kept for the person who has to fix it. */
    private static function reason(mixed $json): string
    {
        $found = '';
        if (is_array($json)) {
            array_walk_recursive($json, function ($v) use (&$found): void {
                if ($found === '' && is_string($v) && preg_match('/[A-Za-z]{3}/', $v)) {
                    $found = trim((string) preg_replace('/[^\x20-\x7E]+|\s+/', ' ', $v));
                }
            });
        }

        return mb_substr($found, 0, 60);
    }

    /**
     * Hard outbound cutover: even a manually selected old pending row or a
     * pre-existing outbox event must never reach ZenHR before this UAE date.
     */
    private function minimumSendLocal(): string
    {
        $value = trim((string) config('zenhr.attendance_send_from_local', '2026-11-15 00:00:00'));
        if (! preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $value)) {
            throw new RuntimeException('Invalid ZenHR minimum send date format.');
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $value, 'Asia/Dubai');
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            throw new RuntimeException('Invalid ZenHR minimum send date.');
        }
        return $value;
    }

    private function assertRole(): void
    {
        if (! in_array(config('adms_instance.role'), ['console', 'dual'], true)
            || ! config('zenhr.enabled')
            || strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)) !== 'at2.superfix.ae') {
            throw new RuntimeException('ZenHR operations allowed only from the AT2 console.');
        }
    }

    /** ZenHR's own employee list is the only source of identity mapping. */
    public function employeeIds(): array
    {
        if ($this->employees !== null && time() - $this->employees[0] < 60) {
            return $this->employees[1];
        }
        $token = app(ZenHrOAuthService::class)->getUsableAccessToken();
        $url = rtrim((string) config('zenhr.api_base'), '/').'/branches/17787/employees';
        $map = [];
        $total = null;
        $totalPages = null;
        $received = 0;

        for ($page = 1; $page <= 100; $page++) {
            if ($page > 1) usleep(350000);
            $response = Http::withToken($token)->acceptJson()->timeout(25)
                ->get($url, ['page' => $page, 'limit' => 100]);
            if (! $response->successful()) {
                throw new RuntimeException('ZenHR employee GET returned HTTP '.$response->status().'.');
            }

            $json = $response->json();
            if (! is_array($json) || ! is_array($json['data'] ?? null)
                || ! is_numeric($json['pagination']['total_entries'] ?? null)) {
                throw new RuntimeException('Invalid ZenHR employee response.');
            }

            $newTotal = (int) $json['pagination']['total_entries'];
            if ($total !== null && $total !== $newTotal) {
                throw new RuntimeException('ZenHR employee list changed during pagination.');
            }
            $total = $newTotal;
            $totalPages ??= max(1, (int) ($json['pagination']['total_pages'] ?? ceil($newTotal / 100)));
            if ($totalPages > 100) {
                throw new RuntimeException('ZenHR employee pagination exceeds 100 pages.');
            }

            foreach ($json['data'] as $employee) {
                // Counted before anything else: a colleague without an employment number does not make the list incomplete.
                $received++;
                if (! is_array($employee)) continue;
                $number = ZenHrRecordValues::scalar($employee['employment_number'] ?? null);
                $id = filter_var($employee['id'] ?? null, FILTER_VALIDATE_INT);
                if ($number === null || $id === false || $id < 1) continue;
                $map[$number][(int) $id] = true;
            }
            if ($page >= $totalPages) break;
        }
        if ($total === null || $received !== $total) {
            throw new RuntimeException('Incomplete employee list; no attendance authorized.');
        }

        $map = array_map(static fn (array $ids): array => array_keys($ids), $map);
        $this->employees = [time(), $map];

        return $map;
    }

    /**
     * Use original SQL StatusId when populated. The migrated SQL database
     * stores StatusId=NULL and Status='Check-In' / 'Check-Out': those are
     * equivalent to 0 / 1 in the confirmed ZenHR bulk request contract.
     *
     * Never infer a sendable status from an ADMS-only row: only the
     * authoritative original SQL Server attendance record may be sent.
     */
    private function oldStatusId(object $item): ?int
    {
        $db = DB::connection('legacy_sqlsrv')->table('dbo.Attendance');

        if ((string) $item->source_kind !== 'dbo') {
            return null;
        }
        $records = $db->where('Id', (int) $item->source_id)
            ->where('DeviceSerialNumber', (string) $item->device_serial)
            ->get(['BadgeNumber', 'VerifyTime', 'StatusId', 'Status']);

        if ($records->isEmpty()) {
            return null;
        }

        $states = [];
        foreach ($records as $r) {
            if (trim((string) $r->BadgeNumber) !== trim((string) $item->badge_number)
                || substr((string) $r->VerifyTime, 0, 19) !== substr((string) $item->punched_at_local, 0, 19)) {
                return null;
            }

            $state = ZenHrLegacyRequestType::fromFields($r->StatusId, $r->Status);
            if ($state === null) return null;
            $states[$state] = true;
        }

        return count($states) === 1 ? (int) array_key_first($states) : null;
    }
}
