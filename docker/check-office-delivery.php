<?php
// Standalone checks, no credentials or device traffic.
namespace App\Models {
    class Device {
        const STATUS_ACTIVE='active',STATUS_OFFLINE='offline';
        public $id=8,$serial_number='CEG9223661162',$status='active',$name='Hili';
        function trashed(){return false;}
    }
}
namespace Illuminate\Support\Facades {
    class DB {
        public static $job;
        static function connection($name){return new self;}
        function selectOne($sql){return (object)['object_id'=>1];}
        function transaction($fn){return $fn();}
        function table($name){return $this;}
        function where(...$args){return $this;}
        function lockForUpdate(){return $this;}
        function exists(){return true;}
        function first(){return self::$job;}
        function update($attrs){foreach ($attrs as $key=>$value) self::$job->$key=$value;}
    }
}
namespace App\Services {
    use App\Models\Device;
    use Illuminate\Support\Facades\DB;
    function now($tz){return time();}
    require __DIR__.'/../app/Services/OfficeDelivery.php';
    require __DIR__.'/../app/Services/FingerprintReviewService.php';
    $n=0;
    $check=function($ok) use (&$n){if (!$ok) throw new \LogicException('Check '.($n+1)); $n++;};
    $d=new Device();
    $check(OfficeDelivery::target($d));
    $d->serial_number='other';
    $check(!OfficeDelivery::target($d));
    $d=new Device();
    $row=(object)['employee_code'=>'909092','template_index'=>2,'biometric_type'=>'fingerprint','employee_id'=>null];
    $check(OfficeDelivery::lab($row));
    $row->employee_id=3;
    $check(!OfficeDelivery::lab($row));
    $state=['device_id'=>8,'return_code'=>'0','status'=>'closed','last_batch_at'=>900];
    $users=[['pin'=>'123']];
    $check(OfficeDelivery::rosterClear($state,$users,8,1000));
    foreach ([['status'=>'open'],['return_code'=>'1'],['last_batch_at'=>100],['device_id'=>9]] as $diff)
        $check(!OfficeDelivery::rosterClear($diff+$state,$users,8,1000));
    foreach ([[],[[]],[['pin'=>'0909092']],[['pin'=>'909092']]] as $bad)
        $check(!OfficeDelivery::rosterClear($state,$bad,8,1000));
    $s=new FingerprintReviewService();
    $job=DB::$job=(object)['state'=>'sent_user','last_result'=>OfficeDelivery::MARK];
    $ack=['ID'=>'1200000002','Return'=>'0'];
    $check(!$s->acknowledge($d,$ack,false) && $job->state==='sent_user');
    $check($s->acknowledge($d,$ack,true) && $job->state==='pending_fp' && $job->last_result===OfficeDelivery::MARK);
    $job->state='sent_fp';
    $check($s->acknowledge($d,$ack,true) && $job->state==='sent_fp');
    $ack['ID']++;
    $check(!$s->acknowledge($d,$ack,false) && $job->state==='sent_fp');
    $check($s->acknowledge($d,$ack,true) && $job->state==='done');
    $job->state='sent_user';$job->last_result=OfficeDelivery::MARK;
    $check($s->acknowledge($d,['ID'=>1200000002,'Return'=>'-1'],true) && $job->state==='failed');
    echo "$n office delivery checks passed.\n";
}
