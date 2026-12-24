<?php
chdir('/var/www/html'); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB; use Illuminate\Support\Facades\Http;
$box = fn () => DB::connection('sqlsrv')->table('adms.zenhr_attendance_outbox');
echo "== 1. OUTBOX ==\n";
foreach ($box()->selectRaw('delivery_state s, last_http_status h, last_error_code e, attempts a, COUNT(*) n, MIN(last_attempt_at) f, MAX(last_attempt_at) l')->groupBy('delivery_state', 'last_http_status', 'last_error_code', 'attempts')->orderBy('delivery_state')->get() as $r) {
    echo str_pad($r->s, 13), ' http=', $r->h ?? '-', ' code=', $r->e ?? '-', ' attempts=', $r->a, ' rows=', $r->n, ' ', substr((string) $r->f, 0, 16), ' .. ', substr((string) $r->l, 0, 16), "\n";
}
try {
    $t = app(App\Services\ZenHrOAuthService::class)->getUsableAccessToken();
    $base = rtrim(config('zenhr.api_base'), '/').'/branches/17787';
    $get = fn (string $p, array $q) => Http::withToken($t)->acceptJson()->timeout(30)->get("$base/$p", $q);
    echo "== 2. EMPLOYEES ==\n"; $all = []; $page = 1;
    do { $r = $get('employees', ['page' => $page, 'limit' => 100]); $j = $r->json(); $all = array_merge($all, $j['data'] ?? []); $pages = (int) ($j['pagination']['total_pages'] ?? 1); usleep(350000); } while ($r->successful() && $page++ < min($pages, 100));
    $num = fn ($e) => is_scalar($e['employment_number'] ?? null) ? trim((string) $e['employment_number']) : '';
    echo 'http=', $r->status(), ' total=', $j['pagination']['total_entries'] ?? '?', ' received=', count($all), ' without_number=', count(array_filter($all, fn ($e) => $num($e) === '')), "\n";
    echo 'fields: ', implode(',', array_keys($all[0] ?? [])), "\n";
    $wait = $box()->where('delivery_state', 'pending')->distinct()->pluck('badge_number')->all();
    foreach ($wait as $b) {
        $same = array_filter($all, fn ($e) => $num($e) === trim($b));
        $near = array_filter($all, fn ($e) => $num($e) !== trim($b) && $num($e) !== '' && ltrim(preg_replace('/\D/', '', $num($e)), '0') === ltrim(trim($b), '0'));
        echo "waiting badge $b: in ZenHR ", count($same), ', similar number ', count($near), "\n";
    }
    echo "== 3. SINGLE PUNCHES IN ZENHR ==\n"; $ids = [];
    foreach ($all as $e) { $ids[$num($e)] = $e['id'] ?? null; }
    $sent = $box()->where('delivery_state', 'sent')->where('delivered_at', '<', now('UTC')->subHours(3)->format('Y-m-d H:i:s'))->orderByDesc('delivered_at')->limit(40)->get(['badge_number', 'punched_at_local'])->unique('badge_number')->take(3);
    foreach ($sent as $s) {
        $at = substr((string) $s->punched_at_local, 0, 19); $day = substr($at, 0, 10);
        $r = $get('attendance_records', ['page' => 1, 'limit' => 25, 'include[]' => 'attendance_record.attendance_details', 'filter[employee_id][]' => $ids[trim($s->badge_number)] ?? 0,
            'filter[attendance_date][from]' => date('Y-m-d', strtotime("$day -1 day")), 'filter[attendance_date][to]' => date('Y-m-d', strtotime("$day +1 day"))]);
        $rows = $r->json('data') ?? []; $flat = json_encode($rows);
        $owners = array_unique(array_map(fn ($x) => $x['employee']['id'] ?? '?', $rows));
        $d = null; foreach ($rows as $x) { foreach (['attendance_details'] as $k) { if (! empty($x[$k])) { $d = is_array($x[$k]) ? (array_is_list($x[$k]) ? $x[$k][0] : $x[$k]) : $x[$k]; break 2; } } }
        echo 'http=', $r->status(), ' records=', count($rows), ' employees_in_answer=', count($owners), ' own=', $owners === [$ids[trim($s->badge_number)] ?? 0] ? 'yes' : 'no', ' punch ', $at, ' found=', str_contains($flat, str_replace(' ', 'T', $at)) ? 'T-format' : (str_contains($flat, $at) ? 'plain' : (str_contains($flat, substr($at, 11, 5)) ? 'only hh:mm' : 'NO')), "\n";
        if (! isset($shown)) { $shown = 1; echo 'record fields: ', implode(',', array_keys($rows[0] ?? [])), "\n", 'detail: ', $d === null ? 'none' : json_encode(is_array($d) ? array_map(fn ($v) => is_array($v) ? 'object('.implode(',', array_keys($v)).')' : (is_string($v) && preg_match('/^\d{4}-|^\d\d:/', $v) ? $v : gettype($v)), $d) : gettype($d)), "\n"; }
        usleep(400000);
    }
} catch (Throwable $e) { echo 'STOPPED: ', substr($e->getMessage(), 0, 160), "\n"; }
echo "== END (read only) ==\n";
