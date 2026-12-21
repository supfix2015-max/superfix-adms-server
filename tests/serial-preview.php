<?php
// Standalone in-memory flow test. Run with php tests/serial-preview.php without Laravel.
namespace App\Models { class Device {public $id=4,$serial_number='TEST';} }
namespace Illuminate\Support\Facades {
 class Cache {
    static $storage=[];
    static function store($x){return new self;}
    function get($k,$v){return self::$storage[$k]??$v;}
    function lock(...$a){return $this;}
    function block($n,$cb){return $cb();}
    function put($k,$v,$t){self::$storage[$k]=$v;return true;}
 }
 class DB {
    static function connection($x){return new self;}
    function __call($n,$args){return $n==='exists'?false:$this;}
 }
}
namespace App\Services {
 class FingerprintReviewService {
    const TABLE='reviews';
    function targets(){return $this;}
    function contains($k,$v){return $v===4;}
 }
 function app($class){return new $class;}
 function encrypt($value){return 'fake-encrypted';}
 require __DIR__.'/../app/Services/FingerprintScan.php';
 function expect($x){if(!$x)throw new \Exception('Unexpected scan state');}
 $d=new \App\Models\Device;
 $scan=new FingerprintScan;
 $mode='serial_only_unverified';
 expect($scan->start($d,5));
 expect($scan->poll($d,$mode)===null);
 expect($scan->start($d,5,true));
 $cmd=$scan->poll($d,$mode);
 $wire=$scan->state($d)['wire'];
 expect($cmd==="C:$wire:DATA QUERY FINGERTMP");
 expect($scan->poll($d,$mode)==='OK');
 $row=['employee_code'=>'00001','template_index'=>'0','template_data'=>'dGVzdA==','is_valid'=>true];
 $scan->stage($d,$wire,[$row,$row]);
 expect(count($scan->state($d)['reported'])===1);
 expect($scan->state($d)['repeats']===1);
 expect($scan->state($d)['seen']===[]);
 expect(!$scan->acknowledge($d,['ID'=>$wire+1,'Return'=>0],$mode));
 expect(!$scan->acknowledge($d,['ID'=>$wire,'Return'=>0],null));
 expect($scan->acknowledge($d,['ID'=>$wire,'Return'=>0],$mode));
 expect(!FingerprintScan::confirmable($scan->state($d),1));
 expect(!$scan->start($d,5,true));
 $d->id=9;
 expect($scan->start($d,5));
 expect(!$scan->start($d,5,true,true));
 $d->id=4;
 expect($scan->state($d)["wire"]===$wire);
 echo "Scenario passed\n";
}
