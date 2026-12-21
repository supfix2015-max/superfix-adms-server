<?php

// Standalone. Never bootstrap Laravel, persist credentials or contact a terminal.
namespace App\Models {
    final class DeviceCommand {
        public function __construct(public int $id, public string $command, public array $parameters) {}
    }
}
namespace App\Services {
    final class SystemClockService {}
}
namespace {
    use App\Models\DeviceCommand;
    use App\Services\AttendancePush\FingerprintCommands as Commands;
    use App\Services\EnrollmentProtocol as Protocol;
    use App\Services\SystemClockService;
    use App\Services\ZKTecoCommandFormatter;

    require_once __DIR__.'/../app/Services/AttendancePush/FingerprintCommands.php';
    require_once __DIR__.'/../app/Services/EnrollmentProtocol.php';
    require_once __DIR__.'/../app/Services/ZKTecoCommandFormatter.php';

    $count = 0;
    $check = static function (bool $ok) use (&$count) {
        if (!$ok) throw new LogicException('Fingerprint check failed at '.($count + 1));
        ++$count;
    };
    $legacy = new ZKTecoCommandFormatter(new SystemClockService());
    $historical = $legacy->format(new DeviceCommand(7, 'ENROLL_FINGERPRINT',
        ['pin'=>'102', 'fid'=>2, 'retry'=>3, 'overwrite'=>true]));
    $check($historical === "C:7:ENROLL_FP PIN=102\tFID=2\tRETRY=3\tOVERWRITE=1");
    $check(Commands::enroll(7,'102',2) === substr($historical,0,-1).'0');
    $job = (object)['id'=>9,'badge'=>'505050','employee_name'=>'Test','finger'=>6,'state'=>'queue_user'];
    $check(Protocol::payload($job) === "C:1600000018:DATA UPDATE USERINFO PIN=505050\tName=Test\tPri=0");
    $job->state = Protocol::ack('user_sent',false,0);
    $check(Protocol::payload($job) === "C:1600000019:ENROLL_FP PIN=505050\tFID=6\tRETRY=3\tOVERWRITE=0");
    $check(Protocol::ack('finger_sent',true,0)==='await_upload');
    $check(Protocol::uploaded('finger_sent')==='await_ack');
    $check(Protocol::ack('await_ack',true,0)==='received');
    $check(Protocol::uploaded('await_upload')==='received');
    $check(Protocol::ack('finger_sent',true,-1)==='failed');
    $check(Protocol::ack('received',true,0)===null);
    $check(Commands::transfer(23,'505050',6,'AQIDBA==') ===
        "C:23:DATA UPDATE FINGERTMP PIN=505050\tFID=6\tSize=8\tValid=1\tTMP=AQIDBA==");
    foreach (range(0,9) as $slot) {
        foreach ([null,4] as $size) {
            $fields = ['pin'=>'0012','template_index'=>$slot,'biometric_type'=>'fingerprint',
                'template_data'=>'AQIDBA==','data_size'=>$size,'is_valid'=>true];
            $check(Commands::transfer(23,'0012',$slot,'AQIDBA==',$size) ===
                $legacy->format(new DeviceCommand(23,'SYNC_BIOMETRICS',$fields)));
        }
    }
    foreach ([[0,'1',0,'YQ=='],[1,"1\n",0,'YQ=='],[1,'1',10,'YQ=='],[1,'1',-1,'YQ=='],
        [1,'1',0,''],[1,'1',0,"YQ==\t"],[1,'1',0,'a'],[1,'1',0,'YQ==',0],[1,'1',0,'YQ==',65537]] as $args) {
        try { Commands::transfer(...$args); $check(false); }
        catch (InvalidArgumentException) { $check(true); }
    }
    echo "$count offline fingerprint checks passed.\n";
}
