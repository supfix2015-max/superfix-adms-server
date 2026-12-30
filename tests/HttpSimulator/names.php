<?php

/**
 * Names on the admin pages: people known only from punches are shown with their name from the original directory,
 * nothing is written for it, and the old enrollment forms are gone.
 * Run: php tests/HttpSimulator/names.php
 */

use App\Models\Employee;
use App\Models\User;
use App\Services\FingerprintInventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\HttpSimulator\Fixture as F;

require __DIR__.'/load.php';
$f = new F;
$ok = fn (bool $v, string $l) => $f->h->check($v, $l);
$f->boot('deliver', ['SESSION_DRIVER' => 'file']);
User::query()->create(['name' => 'Sim Admin', 'email' => 'sim@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true]);
$queries = 0;
$page = function (string $path) use ($f, &$queries) {
    $f->h->reload();
    Auth::guard()->setUser(User::query()->firstOrFail());
    $queries = 0;
    DB::listen(function ($q) use (&$queries) {
        $queries += (int) (str_contains($q->sql, 'BadgeNumber') && str_contains($q->sql, 'Employee'));
    });
    $r = app(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create('https://at2.superfix.ae/admin/'.$path));
    ob_start();
    $r->sendContent();
    $html = (string) ob_get_clean();

    return (object) ['status' => $r->getStatusCode(), 'html' => $html, 'text' => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)))];
};
$insert = fn (string $badge, ?string $name) => $f->db->insert('INSERT INTO dbo.Employee(BadgeNumber,NAME) VALUES(?,?)', [$badge, $name]);

$insert('880002', '');
$insert('880003', 'First Holder');
$insert('880003', 'Second Holder');
Employee::query()->create(['employee_id' => '990020', 'uid' => '990020', 'sync_uid' => '990020', 'name' => 'Chosen Name', 'sync_name' => 'Chosen Name', 'status' => 'ACTIVE']);
$src = $f->t[F::SRC];
$src->handshake();
foreach (['990010', '990011', '990020', '880001', '880002', '880003'] as $i => $pin) {
    $src->punch($pin, "2026-12-30 08:0$i:00");
}
$known = F::name('990010');
$row = fn (string $pin) => $f->db->selectOne('SELECT name,sync_name FROM adms.employees WHERE employee_id=?', [$pin]);
$before = json_encode($f->db->select('SELECT employee_id,name,sync_name,updated_at FROM adms.employees ORDER BY employee_id'));

echo "\n[1] Reception is unchanged\n";
$ok($row('990010')?->name === 'User 990010', 'a punch still creates the same record');
$ok((int) $f->db->selectOne('SELECT COUNT(*) c FROM adms.attendance_logs')->c === 6, 'all six punches stored');

echo "\n[2] Pages\n";
$id = Employee::query()->where('employee_id', '990010')->value('id');
foreach (['credentials', 'attendance', 'employees', "employees/$id", "employees/$id/edit", 'devices/'.$f->id[F::SRC]] as $path) {
    $p = $page($path);
    $ok($p->status === 200 && str_contains($p->text, $known) && ! str_contains($p->text, 'User 990010'), "$path: name instead of the number");
    $ok($queries <= 1, "$path: the directory is read once at most ($queries)");
}
$p = $page('credentials');
$ok(str_contains($p->text, "$known (990010)") && str_contains($p->text, 'Chosen Name (990020)'), 'a name that was already there stays');
$ok(str_contains($p->text, 'User 880001 (880001)'), 'not in the directory: number');
$ok(str_contains($p->text, 'User 880002 (880002)'), 'empty name in the directory: number');
$ok(str_contains($p->text, 'User 880003 (880003)'), 'two different names for one number: number, not a guess');
preg_match_all('/<option value="\d+"[^>]*>\s*([^<]+?) \(\d+\)/', $p->html, $m);
$sorted = $m[1];
usort($sorted, fn ($a, $b) => mb_strtolower($a) <=> mb_strtolower($b));
$ok(count($m[1]) === 6 && $m[1] === $sorted, 'the list is in the order of the names shown');

echo "\n[3] Search and export\n";
$p = $page('employees?search='.urlencode($known));
$ok(str_contains($p->html, '<code>990010</code>') && ! str_contains($p->html, '<code>990011</code>'), 'a person is found by the directory name');
$ok(str_contains($page('employees?search=990011')->html, '<code>990011</code>'), 'and by number');
$p = $page('attendance/export');
$ok(str_contains($p->html, $known) && preg_match('/^Device,Employee,Type,"Verify Type",Time,Status,"Employee ID"/', $p->html) === 1 && str_contains($p->html, ',990010'), 'export: name, and the number in a last column');

echo "\n[4] Old forms\n";
$p = $page('credentials');
$ok(! str_contains($p->html, 'enrollment_device_id') && ! str_contains($p->html, 'name="overwrite"') && ! str_contains($p->html, 'BiometricEnrollment'), 'credentials: form gone');
$ok(str_contains($p->html, 'href="https://at2.superfix.ae/admin/biometrics/enrollment"'), 'credentials: link to Enroll & Distribute');
$ok(str_contains($p->html, 'name="credential_value"') && str_contains($p->html, 'syncCredentialFieldState();'), 'credentials: cards and codes still work');
$p = $page("employees/$id");
$ok(! str_contains($p->html, 'employeeBiometricEnrollmentForm') && str_contains($p->html, 'biometrics/enrollment?lookup=990010'), 'employee page: link opens that employee');
$p = $page('biometrics/enrollment?lookup=990010');
$ok($p->status === 200 && str_contains($p->text, $known), 'the link target knows the employee');

echo "\n[5] Nothing was written, and the directory stays in charge\n";
$ok(json_encode($f->db->select('SELECT employee_id,name,sync_name,updated_at FROM adms.employees ORDER BY employee_id')) === $before, 'employee records are byte for byte the same');
$f->db->update('UPDATE dbo.Employee SET NAME=? WHERE BadgeNumber=?', ['Corrected Name', '990010']);
$ok(str_contains($page('credentials')->text, 'Corrected Name (990010)'), 'a corrected name shows at once');
$ok(! (app(FingerprintInventory::class)->identities(['990010'])['990010']['conflict'] ?? true), 'and does not hold the fingerprints of that person');

echo "\n[6] Directory unavailable\n";
$f->h->reload();
app()->instance(App\Services\EmployeeNames::class, new App\Services\EmployeeNames);
DB::extend('legacy_sqlsrv', fn () => throw new RuntimeException('down'));
DB::purge('legacy_sqlsrv');
$e = Employee::query()->where('employee_id', '990010')->first();
$ok($e->display_name === 'User 990010' && Employee::query()->search('990010')->count() === 1, 'number shown, search still works, no error');

echo "\n{$f->h->checks} checks, ".count($f->h->failures)." failed\n";
exit($f->h->failures ? 1 : 0);
