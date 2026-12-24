<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Asks ZenHR (GET only) whether it holds one particular punch.
 *
 * "Not there" is believed only while the same question about a punch that ZenHR accepted earlier finds that punch.
 * Otherwise the answer is not understood and nothing may be sent again because of it.
 */
final class ZenHrPunchCheck
{
    private const CONTROL = 'zenhr-punch-check-understood';

    /** @var array<string,?array{single:list<string>,summary:list<string>}> */
    private array $asked = [];

    /** @param array<string,list<int>> $employees employment number => ZenHR ids */
    public function __construct(private readonly string $token, private readonly array $employees)
    {
    }

    /** @return string present | absent | unsure */
    public function look(string $badge, string $time): string
    {
        $seen = $this->times($badge, substr($time, 0, 10));

        return match (true) {
            $seen !== null && (in_array($time, $seen['single'], true) || in_array($time, $seen['summary'], true)) => 'present',
            $seen !== null && $this->understood($badge, $time) => 'absent',
            default => 'unsure',
        };
    }

    private function understood(string $badge, string $time): bool
    {
        if (Cache::store('file')->get(self::CONTROL) === true) {
            return true;
        }
        $known = DB::connection('sqlsrv')->table('adms.zenhr_attendance_outbox')->where('delivery_state', 'sent')
            ->where('last_http_status', 202)->whereNull('last_error_code')
            ->whereBetween('delivered_at', [now('UTC')->subDays(7)->format('Y-m-d H:i:s'), now('UTC')->subHour()->format('Y-m-d H:i:s')])
            ->orderByDesc('delivered_at')->limit(3)->get(['badge_number', 'punched_at_local']);
        foreach ($known as $row) {
            $at = substr((string) $row->punched_at_local, 0, 19);
            if (in_array($at, $this->times(trim((string) $row->badge_number), substr($at, 0, 10))['single'] ?? [], true)) {
                Cache::store('file')->put(self::CONTROL, true, 3600);

                return true;
            }
        }

        return false;
    }

    /** Every single punch ZenHR shows for this person around a day, or null if it gave no usable answer. */
    private function times(string $badge, string $day): ?array
    {
        $ids = $this->employees[$badge] ?? [];
        if (count($ids) !== 1) {
            return null;
        }
        $key = $ids[0].' '.$day;
        if (array_key_exists($key, $this->asked)) {
            return $this->asked[$key];
        }
        $this->asked[$key] = null;
        $date = CarbonImmutable::parse($day, 'Asia/Dubai');
        try {
            usleep(300000);
            $response = Http::withToken($this->token)->acceptJson()->timeout(25)
                ->get(rtrim((string) config('zenhr.api_base'), '/').'/branches/'.(int) config('zenhr.attendance_branch_id').'/attendance_records', [
                    'page' => 1, 'limit' => 25,
                    'include[]' => 'attendance_record.attendance_details',
                    'filter[employee_id][]' => $ids[0],
                    // A punch after midnight can belong to the shift of the day before.
                    'filter[attendance_date][from]' => $date->subDay()->toDateString(),
                    'filter[attendance_date][to]' => $date->addDay()->toDateString(),
                ]);
        } catch (\Throwable) {
            return null;
        }
        $records = $response->successful() ? $response->json('data') : null;
        if (! is_array($records)) {
            return null;
        }
        $times = ['single' => [], 'summary' => []];
        foreach ($records as $record) {
            if (! is_array($record) || (int) ($record['employee']['id'] ?? 0) !== $ids[0]) {
                // The filter was not applied: this is not an answer to the question.
                return null;
            }
            array_push($times['single'], ...self::punches($record['attendance_details'] ?? null));
            // First and last of the day: good enough to find a punch, never to miss one.
            array_push($times['summary'], ...self::punches([array_intersect_key($record, array_flip(['entry_time', 'exit_time', 'first_in', 'last_out']))]));
        }

        return $this->asked[$key] = $times;
    }

    /**
     * Wall-clock times in the given entries. ZenHR gives a single punch as a Unix time. Punches are sent as local time
     * without a zone, so that number can mean Dubai or UTC; both readings are kept, they are four hours apart.
     */
    public static function punches(mixed $details): array
    {
        $times = [];
        foreach (is_array($details) ? $details : [] as $detail) {
            foreach (is_array($detail) ? $detail : [] as $name => $value) {
                if ($name === 'request_time' && is_numeric($value) && $value > 1e9) {
                    $at = CarbonImmutable::createFromTimestampUTC((int) ($value > 1e11 ? $value / 1000 : $value));
                    array_push($times, $at->format('Y-m-d H:i:s'), $at->setTimezone('Asia/Dubai')->format('Y-m-d H:i:s'));
                } elseif (is_string($value) && ! in_array($name, ['created_at', 'updated_at'], true)
                    && preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/', $value, $m)) {
                    $times[] = $m[1].' '.$m[2];
                }
            }
        }

        return $times;
    }
}
