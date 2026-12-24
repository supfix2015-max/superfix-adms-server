<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** What the pages show about delivery to ZenHR. Reads the outbox only; never contacts ZenHR. */
final class ZenHrDeliveryStatus
{
    private const OUTBOX = 'adms.zenhr_attendance_outbox';
    private const CACHE = 'zenhr-unknown-employees';

    /** @param array<string,string> $badges badge => missing | ambiguous, from the employee list ZenHR just returned */
    public static function remember(array $badges): void
    {
        Cache::store('file')->put(self::CACHE, ['at' => time(), 'badges' => $badges], 86400);
    }

    private static function box()
    {
        return DB::connection('sqlsrv')->table(self::OUTBOX);
    }

    private static function utc(mixed $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse((string) $value, 'UTC') : null;
    }

    /** What an error code means, in words. */
    public static function explain(?string $code): string
    {
        [$key, $detail] = explode(' ', trim((string) $code), 2) + ['', ''];
        $text = match (true) {
            $key === '' => '',
            $key === 'NO_REPLY' => 'ZenHR did not answer in time',
            $key === 'NO_CONNECTION' => 'ZenHR could not be reached',
            $key === 'INTERRUPTED' => 'The system restarted while sending',
            $key === 'FOUND_IN_ZENHR' => 'Found in ZenHR',
            $key === 'HELD_BY_OPERATOR' => 'Held by an administrator',
            $key === 'MARKED_BY_OPERATOR' => 'Marked as recorded by an administrator',
            $key === 'POST_OR_TOKEN_UNCERTAIN', $key === 'ZENHR_NON_202' => 'No confirmation from ZenHR',
            in_array($key, ['HTTP_401', 'HTTP_403'], true) => 'ZenHR refused the connection (permission)',
            $key === 'HTTP_429' => 'ZenHR asked to slow down',
            str_starts_with($key, 'HTTP_4') => 'Refused by ZenHR ('.substr($key, 5).')',
            str_starts_with($key, 'HTTP_') => 'ZenHR had an error ('.substr($key, 5).')',
            default => $key,
        };

        return $text.($detail !== '' ? ': '.$detail : '');
    }

    public function overview(): array
    {
        $day = CarbonImmutable::now('Asia/Dubai')->startOfDay();
        $counts = self::box()->groupBy('delivery_state')->selectRaw('delivery_state, COUNT(*) AS n')->pluck('n', 'delivery_state');
        $worker = self::utc(DB::connection('sqlsrv')->table('adms.zenhr_attendance_cursors')->where('id', 1)->value('updated_at'));
        $unmatched = $this->unmatched();
        $pace = ZenHrDeliveryRecovery::pace();
        $on = config('zenhr.attendance_auto_send', false) && config('zenhr.attendance_post_enabled', false) && config('zenhr.outbox_auto_collect', false);
        $alive = $worker !== null && $worker->greaterThan(now('UTC')->subMinutes(10));
        $waiting = (int) ($counts['pending'] ?? 0);

        return [
            'state' => match (true) {
                ! $on => 'off',
                ! $alive => 'stopped',
                $pace['wait'] > 0 => 'waiting',
                default => 'running',
            },
            'why' => self::explain($pace['why']),
            'wait' => $pace['wait'],
            'worker_at' => $worker,
            'last_accepted' => self::utc(self::box()->where('delivery_state', 'sent')->max('delivered_at')),
            'accepted_today' => self::box()->where('delivery_state', 'sent')->where('delivered_at', '>=', $day->utc()->format('Y-m-d H:i:s'))->count(),
            'accepted' => (int) ($counts['sent'] ?? 0),
            'pending' => $waiting,
            'queue' => max(0, $waiting - array_sum(array_column($unmatched, 'punches')) - $this->otherTypes()->sum('punches')),
            'uncertain' => (int) ($counts['unknown'] ?? 0) + (int) ($counts['inflight'] ?? 0),
            'refused' => (int) ($counts['failed'] ?? 0),
            'unmatched' => $unmatched,
        ];
    }

    /** People whose number ZenHR does not know, with everything that waits for them. */
    public function unmatched(): array
    {
        $known = Cache::store('file')->get(self::CACHE)['badges'] ?? [];
        if ($known === []) {
            return [];
        }
        $names = self::names(array_map('strval', array_keys($known)));

        return self::box()->where('delivery_state', 'pending')->whereIn('badge_number', array_map('strval', array_slice(array_keys($known), 0, 1000)))
            ->groupBy('badge_number')->selectRaw('badge_number, COUNT(*) AS punches, MIN(punched_at_local) AS first_at, MAX(punched_at_local) AS last_at')
            ->orderByRaw('COUNT(*) DESC')->get()
            ->map(fn ($r) => ['badge' => (string) $r->badge_number, 'name' => $names[(string) $r->badge_number] ?? null, 'punches' => (int) $r->punches,
                'first' => substr((string) $r->first_at, 0, 16), 'last' => substr((string) $r->last_at, 0, 16), 'why' => $known[(string) $r->badge_number] ?? 'missing'])->all();
    }

    /** Overtime and break punches: ZenHR accepts in and out only, so these wait for a decision. */
    public function otherTypes()
    {
        $known = array_map('strval', array_keys(Cache::store('file')->get(self::CACHE)['badges'] ?? []));

        return self::box()->where('delivery_state', 'pending')->whereNotIn('direction', ['check-in', 'check-out', 'checkin', 'checkout'])
            ->when($known, fn ($q) => $q->whereNotIn('badge_number', array_slice($known, 0, 1000)))
            ->groupBy('direction')->selectRaw('direction, COUNT(*) AS punches')->get();
    }

    /** Refused, uncertain and held punches, newest first. */
    public function problems(int $limit = 100): array
    {
        $rows = self::box()->where(fn ($q) => $q->whereIn('delivery_state', ['failed', 'unknown', 'inflight'])
            ->orWhere(fn ($q) => $q->where('delivery_state', 'pending')->where('attempts', '>', 0))
            ->orWhere(fn ($q) => $q->where('delivery_state', 'needs_review')->where('last_error_code', 'HELD_BY_OPERATOR')))
            ->orderByDesc('punched_at_local')->limit($limit)
            ->get(['event_key', 'badge_number', 'device_serial', 'punched_at_local', 'direction', 'delivery_state', 'attempts', 'last_error_code', 'last_attempt_at', 'updated_at']);
        $names = self::names($rows->pluck('badge_number')->map(fn ($b) => (string) $b)->unique()->values()->all());

        return $rows->map(function ($r) use ($names) {
            $last = self::utc($r->last_attempt_at);
            $next = match ($r->delivery_state) {
                'failed' => (int) $r->attempts < ZenHrDeliveryRecovery::RETRY_LIMIT && $last ? $last->addHours(ZenHrDeliveryRecovery::RETRY_HOURS) : null,
                'unknown' => max($last, self::utc($r->updated_at))?->addMinutes(ZenHrDeliveryRecovery::SETTLE_MINUTES),
                default => null,
            };

            return (object) ['key' => (string) $r->event_key, 'badge' => (string) $r->badge_number, 'name' => $names[(string) $r->badge_number] ?? null,
                'time' => substr((string) $r->punched_at_local, 0, 19), 'direction' => (string) $r->direction, 'state' => (string) $r->delivery_state,
                'attempts' => (int) $r->attempts, 'reason' => self::explain($r->last_error_code), 'next' => $next];
        })->all();
    }

    /** @param list<string> $badges */
    public static function names(array $badges): array
    {
        try {
            $names = [];
            foreach (array_chunk($badges, 1000) as $some) {
                $names += DB::connection('legacy_sqlsrv')->table('dbo.Employee')->whereIn('BadgeNumber', $some)
                    ->groupBy('BadgeNumber')->havingRaw('COUNT(*) = 1')->selectRaw('BadgeNumber, MAX(NAME) AS n')->pluck('n', 'BadgeNumber')->all();
            }

            return array_map(fn ($n) => trim((string) $n), $names);
        } catch (\Illuminate\Database\QueryException) {
            return [];
        }
    }

    // ---- Decisions of an administrator ---------------------------------------

    /** @return int number of punches changed */
    public function decide(string $action, array $keys, ?string $badge, int $actor): int
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        $box = fn (array $states) => self::box()->whereIn('delivery_state', $states)
            ->when($badge === null, fn ($q) => $q->whereIn('event_key', $keys))
            ->when($badge !== null, fn ($q) => $q->where('badge_number', $badge));
        $changed = match ($action) {
            // Goes out alone at the next cycle.
            'send' => $box(['failed', 'unknown'])->update(['delivery_state' => 'pending', 'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts ELSE 1 END'), 'updated_at' => $now]),
            'recorded' => $box(['failed', 'unknown'])->update(['delivery_state' => 'sent', 'last_error_code' => 'MARKED_BY_OPERATOR', 'delivered_at' => $now, 'updated_at' => $now]),
            'hold' => $box(['pending', 'failed', 'unknown'])->update(['delivery_state' => 'needs_review', 'last_error_code' => 'HELD_BY_OPERATOR', 'updated_at' => $now]),
            'release' => $box(['needs_review'])->where('last_error_code', 'HELD_BY_OPERATOR')->update(['delivery_state' => 'pending', 'last_error_code' => null, 'updated_at' => $now]),
            default => 0,
        };
        \Illuminate\Support\Facades\Log::notice('ZenHR delivery decision', ['action' => $action, 'punches' => $changed, 'admin' => $actor]);

        return $changed;
    }
}
