<?php
// In-memory test doubles. Standalone PHP only, no Laravel bootstrap or terminal traffic.
namespace Illuminate\Support\Facades {
    final class Cache {
        public static array $data=[];
        public static function store($name) { return new self(); }
        public function get($k) { return self::$data[$k]??null; }
        public function put($k,$v,$ttl) { self::$data[$k]=$v;return true; }
        public function add($k,$v,$ttl) { return !isset(self::$data[$k]) && $this->put($k,$v,$ttl); }
        public function lock($k,$ttl) { return $this; }
        public function block($t,$fn) { return $fn(); }
    }
}
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public static function withMessages($messages) { return new self(); }
    }
}
namespace App\Models {
    class Device {
        public int $id=18;
        public string $serial_number='BZD5261200843';
        public array $raw_config=[];
    }
}
namespace App\Services {
    use App\Models\Device;
    use Illuminate\Validation\ValidationException;
    use Illuminate\Support\Facades\Cache;
    class EmployeeEnrollment {
        const OFFICE_SERIAL='BZD5261200843';
        public bool $available=true;
        public array $taken=[];
        public function officePinFree($pin){return !in_array($pin,$this->taken,true);}
        public function officeTestBlocker($d,$pin){return $this->available && $this->officePinFree($pin) ? null : "Busy";}
    }
    function time(){return $GLOBALS['clock'];}
    require_once __DIR__.'/../app/Services/PushDiagnostics.php';
    require_once __DIR__.'/../app/Services/OfficeEnrollmentTest.php';
    $count=0;
    $check=static function($v) use (&$count){if (!$v) throw new \LogicException('Test failed: '.($count+1));++$count;};
    $deny=static function($fn) use ($check) {
        try {$fn();$check(false);} catch(ValidationException) {$check(true);}
    };
    $clock=1000;
    $d=new Device();
    $test=new OfficeEnrollmentTest();
    $en=new EmployeeEnrollment();
    $start=fn()=>$test->start($d,1,$en,'909092');
    $deny($start);
    $d->raw_config=[PushDiagnostics::POLL=>['at'=>1000]];
    $clock=1180;
    $deny($start);
    $clock=999;
    $deny($start);
    $clock=1000;
    $check($test->candidate($en)==='909092');
    $deny(fn()=>$test->start($d,1,$en,'909091'));
    $deny(fn()=>$test->start($d,1,$en,'909094'));
    $en->taken=['909092'];
    $deny($start);
    $check($test->candidate($en)==='909093');
    $test->start($d,1,$en,'909093');
    $check($test->status()['pin']==='909093');
    $en->taken[]='909093';
    $check($test->poll($d,$en)===null && $test->status()['state']==='held');
    Cache::$data=[];
    $en->taken=OfficeEnrollmentTest::CANDIDATES;
    $check($test->candidate($en)===null);
    $en->taken=['909092'];
    $test->start($d,1,$en,'909093');
    $en->taken=[];
    $check(str_contains($test->poll($d,$en),'PIN=909093'.chr(9)));
    $test->observed($d,[['employee_code'=>'909092','template_index'=>'2','biometric_type'=>'fingerprint','template_data'=>'mock']]);
    $check(!$test->status()['upload']);
    Cache::$data=[];
    $other=clone $d;
    $other->serial_number='OTHER';
    $deny(fn()=>$test->start($other,1,$en,'909092'));
    $deny(fn()=>$test->start($d,0,$en,'909092'));
    $en->available=false;
    $deny($start);
    $en->available=true;
    $start();
    $deny($start);
    $check($test->poll($other,$en)===null);
    $check($test->status()['state']==='waiting');
    $test->cancel();
    $check($test->poll($d,$en)===null);
    Cache::$data=[];
    $start();
    $clock+=120;
    $check($test->status()['state']==='expired' && $test->poll($d,$en)===null);
    Cache::$data=[];
    $start();
    $en->available=false;
    $check($test->poll($d,$en)===null && $test->status()['state']==='held');
    $en->available=true;
    foreach([0,-1] as $rc) {
        Cache::$data=[];
        $start();
        $id=$test->status()['wire'];
        $ack=['ID'=>$id,'CMD'=>'ENROLL_FP','Return'=>$rc];
        $check(!$test->reply($d,$ack));
        $check($test->poll($d,$en)==="C:$id:ENROLL_FP PIN=909092\tFID=2\tRETRY=3\tOVERWRITE=0");
        $check($test->poll($d,$en)===null);
        $check(!$test->reply($other,$ack));
        $check(!$test->reply($d,['ID'=>$id+1]+$ack));
        $check(!$test->reply($d,['CMD'=>'OTHER']+$ack));
        $check($test->reply($d,$ack) && $test->status()['code']===$rc);
        $check(!$test->reply($d,$ack));
        $row=['employee_code'=>'909092','template_index'=>'2','biometric_type'=>'fingerprint','template_data'=>'mock-only'];
        $test->observed($d,[['template_index'=>'3']+$row]);
        $check(!$test->status()['upload']);
        $test->observed($d,[$row]);
        $check($test->status()['upload'] && !str_contains(json_encode(Cache::$data),'mock-only'));
    }
    echo "$count office lab checks passed.\n";
}
