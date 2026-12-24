<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Brings punches whose delivery did not end with an acceptance to an end, without stopping the others.
 *
 * unknown  the batch was refused, or ZenHR did not answer: after a while ZenHR is asked about each punch.
 *          There: sent. Not there: sent again alone, so that the one that causes a refusal is found.
 * failed   refused alone: this punch is the reason. Tried again once a day, because the cause is usually
 *          corrected in ZenHR by a person.
 *
 * No table changes: state, code, attempts and times of adms.zenhr_attendance_outbox are enough, and survive a restart.
 */
final class ZenHrDeliveryRecovery
{
    private const OUTBOX = 'adms.zenhr_attendance_outbox';
    /** ZenHR books an accepted batch later ("it may take some time to reflect"): no question before this. */
    public const SETTLE_MINUTES = 15;
    private const CRASHED_MINUTES = 10;
    private const PER_CYCLE = 20;
    public const RETRY_HOURS = 24;
    public const RETRY_LIMIT = 45;

    private static function box()
    {
        return DB::connection('sqlsrv')->table(self::OUTBOX);
    }

    private static function ago(int $minutes): string
    {
        return now('UTC')->subMinutes($minutes)->format('Y-m-d H:i:s');
    }

    private static function code(?string $stored): string
    {
        return explode(' ', trim((string) $stored))[0];
    }

    /**
     * How the next batch may leave: how many punches, or how many seconds to wait first.
     * Derived from the last attempt alone.
     *
     * @return array{size:int,wait:int,why:?string}
     */
    public static function pace(int $size = ZenHrLegacyAttendanceSender::MAX_LIMIT): array
    {
        $last = self::box()->whereNotNull('last_attempt_at')->orderByDesc('last_attempt_at')->orderByDesc('updated_at')
            ->first(['delivery_state', 'last_error_code', 'last_attempt_at']);
        $code = $last ? self::code($last->last_error_code) : '';
        if ($code === '' || $last->delivery_state === 'sent') {
            return ['size' => $size, 'wait' => 0, 'why' => null];
        }
        $minutes = match (true) {
            in_array($code, ['HTTP_401', 'HTTP_403'], true) => 10,
            in_array($code, ['HTTP_429', 'NO_CONNECTION'], true) => 2,
            // One refusal is about one punch. Several people in a row without a success is about something else.
            str_starts_with($code, 'HTTP_4') => self::refusedSinceSuccess() >= 5 ? 10 : 0,
            default => 5,
        };
        $wait = $minutes * 60 - (int) CarbonImmutable::parse($last->last_attempt_at, 'UTC')->diffInSeconds(now('UTC'), true);

        // The first one after a problem goes alone.
        return ['size' => 1, 'wait' => max(0, $wait), 'why' => $code];
    }

    /** People refused alone since the last success. A refused batch says nothing about how many of its people are the reason. */
    private static function refusedSinceSuccess(): int
    {
        $success = self::box()->where('delivery_state', 'sent')->max('last_attempt_at');

        return self::box()->where('delivery_state', 'failed')->where('last_error_code', 'like', 'HTTP_4%')
            ->when($success, fn ($q) => $q->where('last_attempt_at', '>', $success))->distinct()->count('badge_number');
    }

    /** Local bookkeeping first, then questions to ZenHR. Returns counts for the log. */
    public function run(ZenHrLegacyAttendanceSender $sender): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        // The process died between claiming and hearing the answer, for example during a deployment.
        $crashed = self::box()->where('delivery_state', 'inflight')->where('last_attempt_at', '<', self::ago(self::CRASHED_MINUTES))
            ->update(['delivery_state' => 'unknown', 'last_error_code' => 'INTERRUPTED', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now]);
        $again = self::box()->where('delivery_state', 'failed')->where('attempts', '<', self::RETRY_LIMIT)
            ->where('last_attempt_at', '<', self::ago(self::RETRY_HOURS * 60))
            ->update(['delivery_state' => 'pending', 'updated_at' => $now]);
        $result = ['interrupted' => $crashed, 'daily_retry' => $again, 'found' => 0, 'missing' => 0, 'unsure' => 0];

        $rows = self::box()->where('delivery_state', 'unknown')
            ->where(fn ($q) => $q->whereNull('last_attempt_at')->orWhere('last_attempt_at', '<', self::ago(self::SETTLE_MINUTES)))
            // After an answer that settled nothing, the others get their turn first.
            ->where('updated_at', '<', self::ago(self::SETTLE_MINUTES))
            ->orderBy('updated_at')->orderBy('event_key')->limit(self::PER_CYCLE)
            ->get(['event_key', 'badge_number', 'punched_at_local', 'last_http_status', 'last_error_code']);
        if ($rows->isEmpty()) {
            return $result;
        }
        $check = app(ZenHrPunchCheck::class, ['token' => app(ZenHrOAuthService::class)->getUsableAccessToken(), 'employees' => $sender->employeeIds()]);
        foreach ($rows as $row) {
            $verdict = $check->look(trim((string) $row->badge_number), substr((string) $row->punched_at_local, 0, 19));
            // ZenHR refused this request in so many words: sending again one by one is what it asks for.
            $refused = str_starts_with(self::code($row->last_error_code), 'HTTP_4');
            $change = match (true) {
                $verdict === 'present' => ['delivery_state' => 'sent', 'delivered_at' => now('UTC')->format('Y-m-d H:i:s'), 'last_error_code' => 'FOUND_IN_ZENHR'],
                $verdict === 'absent' || $refused => ['delivery_state' => 'pending'],
                default => [],
            };
            self::box()->where('event_key', $row->event_key)->where('delivery_state', 'unknown')
                ->update($change + ['updated_at' => now('UTC')->format('Y-m-d H:i:s')]);
            $result[$verdict === 'present' ? 'found' : ($change === [] ? 'unsure' : 'missing')]++;
        }

        return $result;
    }
}
