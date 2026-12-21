<?php
// Standalone test with synthetic identities and isolated configuration.
namespace App\Services;
function config(string $key,$default=null) {
    return ['app.key'=>'local-fixture','fingerprint_approvals.excluded'=>['00099']][$key] ?? $default;
}
foreach (['FingerprintApproval','DeviceEmployeeRegistrationService','FingerprintInventory','FingerprintScan'] as $file) {
    require_once __DIR__."/../app/Services/".$file.'.php';
}
$checks=0;
function checkApproval(bool $ok,string $label): void {
    global $checks;
    if (!$ok) throw new \RuntimeException($label);
    $checks++;
}
$pending=['names'=>['Ali'],'states'=>['pending'=>true]];
checkApproval(FingerprintApproval::registrationIssue('001','Ali',$pending)==='','pending registration');
checkApproval(FingerprintApproval::registrationIssue('001','Omar',$pending)==='Name conflict','different names');
checkApproval(FingerprintApproval::registrationIssue('001','Ali',['directory'=>['']])!=='','empty name');
checkApproval(FingerprintApproval::registrationIssue('001','Ali',['directory'=>['Ali','Ali']])!=='','duplicate badge');
checkApproval(FingerprintApproval::registrationIssue('001','Ali',['states'=>['rejected'=>true]])!=='','rejected');
checkApproval(FingerprintApproval::registrationIssue('00099','Ali',$pending)==='Excluded','blocked registration');
checkApproval(FingerprintApproval::reason('00099',['directory'=>['Ali']])==='Excluded','exclude on sync');
checkApproval(FingerprintApproval::reason('99',['directory'=>['Ali']])==='','leading zeroes');
checkApproval(FingerprintApproval::reason('001',$pending)==='Pending registration','pending synchronization held');
checkApproval(FingerprintApproval::reason('001',['directory'=>['Ali'],'conflict'=>true])==='Name conflict','name hold');
checkApproval(FingerprintApproval::reason('001',[])==='No directory record','missing record');
checkApproval(FingerprintApproval::reason('001',['directory'=>[' ']])==='Empty directory name','blank record');
$report=['slots'=>['001:6'=>[1,1,2],'001:7'=>[1,1]]];
checkApproval(FingerprintApproval::disputed($report,'001:6'),'disputed finger');
checkApproval(!FingerprintApproval::disputed($report,'001:7'),'unrelated finger');
$stamp=FingerprintApproval::stamp(1,'sync',['001:7'=>[4,6]]);
checkApproval(!hash_equals($stamp,FingerprintApproval::stamp(1,'sync',['001:7'=>[4,7]])),'changed destination');
checkApproval(!hash_equals($stamp,FingerprintApproval::stamp(2,'sync',['001:7'=>[4,6]])),'wrong reviewer');
checkApproval(!hash_equals($stamp,FingerprintApproval::stamp(1,'registration',['001:7'=>[4,6]])),'wrong action');
checkApproval(!FingerprintScan::trusted('serial_only_unverified'),'preview only');
echo "$checks approval checks passed\n";
