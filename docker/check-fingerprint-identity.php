<?php
// Offline build checks. No application bootstrap, secrets, SQL or physical device.
require __DIR__.'/../vendor/autoload.php';

use App\Services\FingerprintIdentityService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

$row = (object)['id'=>1,'device_id'=>2,'employee_code'=>'001','template_index'=>'6','template_data'=>'synthetic'];
$link = (object)['source_biometric_id'=>1,'source_device_id'=>2,'source_code'=>'001',
    'finger_slot'=>6,'version_hash'=>strtoupper(hash('sha256','synthetic'))];
if (!FingerprintIdentityService::matchesSource($row,$link)) {
    throw new RuntimeException('Unchanged source rejected.');
}
foreach (['id'=>3,'device_id'=>4,'employee_code'=>'1','template_index'=>'7','template_data'=>'changed'] as $key=>$value) {
    $changed=clone $row;
    $changed->$key=$value;
    if (FingerprintIdentityService::matchesSource($changed,$link)) {
        throw new RuntimeException("Stale fingerprint link accepted for $key.");
    }
}
require __DIR__.'/check-enrollment.php';
require __DIR__.'/check-terminal-policy.php';
foreach (['Services/TerminalRegistry','Services/TerminalPolicy','Http/Controllers/Admin/TerminalRegistryController','Services/EmployeeEnrollment','Services/EnrollmentProtocol','Http/Controllers/Admin/EmployeeEnrollmentController','Services/FingerprintApproval','Http/Controllers/Admin/FingerprintApprovalController','Services/FingerprintReport','Http/Controllers/Admin/FingerprintReportController','Services/FingerprintScan','Services/FingerprintInventory','Http/Controllers/Admin/FingerprintInventoryController'] as $class) {
    token_get_all(file_get_contents(__DIR__."/../app/$class.php"),TOKEN_PARSE);
}
$compiler=new BladeCompiler(new Filesystem(),sys_get_temp_dir());
foreach (['biometrics/devices','biometrics/enrollment','biometrics/approvals','biometrics/report','biometrics/inventory','layout','biometrics/confirm-identity','biometrics/new-fingerprints','biometrics/review','employees/device-registration'] as $view) {
    $blade=file_get_contents(__DIR__."/../resources/views/admin/$view.blade.php");
    token_get_all($compiler->compileString($blade),TOKEN_PARSE);
}
echo "Fingerprint identity binding and Blade syntax checks passed.\n";
