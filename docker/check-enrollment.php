<?php
use App\Services\EnrollmentProtocol as Protocol;
require_once __DIR__.'/../app/Services/AttendancePush/FingerprintCommands.php';
require_once __DIR__.'/../app/Services/EnrollmentProtocol.php';
(function () {
    $check=static function ($v) { if (!$v) throw new RuntimeException('Enrollment protocol test failed'); };
    $job=(object)['id'=>1,'badge'=>'123','employee_name'=>'Example','finger'=>0,'state'=>'queue_user'];
    $check(Protocol::payload($job)==="C:1600000002:DATA UPDATE USERINFO PIN=123\tName=Example\tPri=0");
    $check(Protocol::ack('user_sent',true,0)===null);
    $check(Protocol::ack('user_sent',false,-1)==='failed');
    $job->state=Protocol::ack('user_sent',false,0);
    $check(Protocol::payload($job)==="C:1600000003:ENROLL_FP PIN=123\tFID=0\tRETRY=3\tOVERWRITE=0");
    $check(Protocol::uploaded('queue_finger')===null);
    $check(Protocol::uploaded(Protocol::ack('finger_sent',true,0))==='received');
    $check(Protocol::ack(Protocol::uploaded('finger_sent'),true,0)==='received');
    $check(Protocol::ack('await_ack',true,-2)==='failed');
    $check(Protocol::ack('received',true,0)===null);
    $check(!Protocol::protectedTransport(false,'192.0.2.1','https',[]));
    $check(Protocol::protectedTransport(false,'192.0.2.1','https',['192.0.2.1']));
    $check(!Protocol::protectedTransport(false,'192.0.2.1','http',['192.0.2.1']));
    $job->employee_name="Test\tPri=1";
    try { Protocol::payload($job); throw new RuntimeException('Invalid name accepted'); }
    catch (InvalidArgumentException) {}
    echo "Enrollment protocol checks passed.\n";
})();
