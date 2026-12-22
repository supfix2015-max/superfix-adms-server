<?php
declare(strict_types=1);

use App\Services\AttendancePush\{Channel, VendorSession, SetupEvidence};
use App\Services\{EnrollmentProtocol, PushDiagnostics};

foreach (['PushDiagnostics','EnrollmentProtocol','AttendancePush/FingerprintCommands',
    'AttendancePush/VendorSession','AttendancePush/Channel','AttendancePush/SetupEvidence'] as $file) {
    require_once __DIR__.'/../app/Services/'.$file.'.php';
}

(function () {
    $count=0;
    $check=static function(bool $ok) use (&$count) {
        if (!$ok) throw new LogicException('Workflow failure at '.($count+1));
        ++$count;
    };
    $sample = PushDiagnostics::sample('/iclock/cdata',['options'=>'all','pushver'=>'2.4.1'],false,false,false,1000)
        + PushDiagnostics::sample('/iclock/getrequest',[],false,false,false,1010)
        + ['pushver'=>'2.4.1','private'=>'never-output'];
    $report=SetupEvidence::report($sample,1020);
    $check($report['contact']==='poll_observed' && $report['push_version']==='2.4.1');
    $check(!$report['setup_key_present'] && !$report['poll_token_matched'] && !$report['poll_https_confirmed']);
    $check(!str_contains(json_encode($report),'never-output'));
    $check(SetupEvidence::report([],1020)['contact']==='setup_missing');
    $check(SetupEvidence::report($sample,1190)['contact']==='poll_stale');
    $sample[PushDiagnostics::INIT]=['at'=>1015,'present'=>true];
    $check(SetupEvidence::report($sample,1020)['contact']==='waiting_for_poll_after_setup');
    $sample[PushDiagnostics::POLL]=['at'=>1016,'https'=>true,'token'=>'matched'];
    $check(SetupEvidence::report($sample,1020)['push_encryption']==='unconfirmed');

    // Fixed test doubles only. Opaque labels represent packets, not a cipher.
    foreach (['ack-first','upload-first','device-error','wrong-serial','unverified'] as $mode) {
        $sdk = new class implements VendorSession {
            public bool $verified=true;
            public array $events=[];
            public array $outputs=[];
            public function supports(string $s,string $v):bool {return $s==='TEST' && $v==='2.4.1';}
            public function begin(string $s,string $v,string $key):string {return 'test-key';}
            public function finish(string $v):string {return 'test-reply';}
            public function verifiedFor(string $s,string $v):bool {return $this->verified && $this->supports($s,$v);}
            public function open(string $path,string $packet):string {
                [$route,$event]=$this->events[$packet] ?? [null,null];
                if ($route!==$path) throw new RuntimeException();
                unset($this->events[$packet]);
                return $event;
            }
            public function seal(string $path,string $text):string {
                $this->outputs[]=$text;
                return 'opaque-'.count($this->outputs);
            }
            public function close():void {$this->verified=false;}
        };
        $ch=Channel::start('TEST',['TEST'],$sdk);
        $check($ch->negotiate('2.4.1')==="PushProtVer=2.4.1\r\n");
        $ch->exchange('TEST','publickey','PublicKey=fixture');
        $ch->exchange('TEST','factors','Factors=fixture');
        $sdk->verified=$mode!=='unverified';
        $job=(object)['id'=>9,'badge'=>'505050','employee_name'=>'Test','finger'=>6,'state'=>'queue_user'];
        $step=static function(string $endpoint,string $event) use ($ch,$sdk,$job,$mode) {
            $path='/iclock/'.$endpoint;
            $label='packet-'.count($sdk->outputs);
            $sdk->events[$label]=[$path,$event];
            return $ch->handle($mode==='wrong-serial'?'OTHER':'TEST',$path,$label,
                static function($message) use ($job,$mode) {
                    if ($message==='poll') {
                        $cmd=EnrollmentProtocol::payload($job);
                        $job->state=$job->state==='queue_user'?'user_sent':'finger_sent';
                        return $cmd;
                    }
                    $job->state=match ($message) {
                        'user-ack'=>EnrollmentProtocol::ack($job->state,false,0),
                        'finger-ack'=>EnrollmentProtocol::ack($job->state,true,$mode==='device-error'?-1:0),
                        'upload'=>EnrollmentProtocol::uploaded($job->state),
                    };
                    return 'OK';
                });
        };
        if (in_array($mode,['wrong-serial','unverified'],true)) {
            try { $step('getrequest','poll'); $check(false); }
            catch (RuntimeException $e) { $check($job->state==='queue_user' && !$sdk->outputs); }
            continue;
        }
        $check($step('getrequest','poll')==='opaque-1');
        $check($sdk->outputs[0]==="C:1600000018:DATA UPDATE USERINFO PIN=505050\tName=Test\tPri=0");
        $step('devicecmd','user-ack');
        $step('getrequest','poll');
        $check($sdk->outputs[2]==="C:1600000019:ENROLL_FP PIN=505050\tFID=6\tRETRY=3\tOVERWRITE=0");
        if ($mode==='upload-first') $step('cdata','upload');
        $step('devicecmd','finger-ack');
        if ($mode==='ack-first') {
            $check($job->state==='await_upload');
            $step('cdata','upload');
        }
        $check($job->state===($mode==='device-error'?'failed':'received'));
        $ch->close();
    }
    echo "$count offline workflow checks passed.\n";
})();
