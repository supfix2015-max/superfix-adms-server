<?php
// Standalone in-memory checks. No production services, SQL or terminal connections.
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public static function withMessages($fields) { return new self(); }
    }
}
namespace App\Models {
    class Device {
        public static function query() { return new self(); }
        public function where($field,$serial) { if ($serial!=='OFFICE') throw new \Exception(); return $this; }
        public function limit($n){return $this;}
        public function pluck($field){return $this;}
        public function count(){return 1;}
        public function first(){return 22;}
    }
}
namespace App\Services {
    use Illuminate\Validation\ValidationException;
    function config($key) { return 'mock-key'; }
    function collect($data) {return $data;}
    function abort($code) {throw new \DomainException();}
    final class EmployeeEnrollment {const OFFICE_SERIAL='OFFICE';}
    final class FingerprintReviewService {const HASH_SQL='version';}
    final class TerminalRegistry {
        const EVENTS='events';
        public static array $events=[];
        public static array $receipts=[];
        public static function db(){return new self();}
        public static function audit($serial,$event,$ref,$actor){
            self::$events[]=(object)['serial'=>$serial,'event_name'=>$event,'detail'=>$ref,'actor'=>$actor];
        }
        public function transaction($fn,$tries){return $fn();}
        public function table($name){
            $this->items=match ($name) {self::EVENTS=>self::$events,'adms.employee_biometrics'=>self::$receipts};
            return $this;
        }
        private array $items=[];
        public function where($field,$value){return $this->whereIn($field,[$value]);}
        public function whereIn($field,$values){
            $this->items=array_values(array_filter($this->items,fn($o)=>in_array($o->$field,$values,true)));
            return $this;
        }
        public function __call($name,$args){
            if (!in_array($name,['select','selectRaw','whereRaw','lockForUpdate','orderByDesc'])) throw new \Exception($name);
            return $this;
        }
        public function get($fields){return $this->items;}
        public function exists(){return count($this->items)>0;}
        public function first(){return $this->items[0]??null;}
        public function simplePaginate($n,$fields,$page){return new class($this->items) extends \ArrayObject {
            public function setCollection($items){$this->exchangeArray($items);}
        };}
    }
    require_once __DIR__.'/../app/Services/FingerprintApproval.php';
    require_once __DIR__.'/../app/Services/OfficeFingerprintInbox.php';
    $count=0;
    $check=static function($ok) use (&$count){if(!$ok) throw new \LogicException('Receipt check '.($count+1));++$count;};
    $deny=static function($fn) use ($check){
        try {$fn();$check(false);} catch(ValidationException|\DomainException) {$check(true);}
    };
    $office=new OfficeFingerprintInbox();
    $row=(object)['id'=>1,'device_id'=>22,'employee_code'=>'909092','template_index'=>'2',
        'biometric_type'=>'fingerprint','updated_at'=>'2026-12-22','is_valid'=>1,'version_hash'=>str_repeat('A',64)];
    $other=clone $row;
    $other->id=2;
    $other->device_id=3;
    TerminalRegistry::$receipts=[$row,$other];
    $ref=$office::reference($row);
    $data=$office->dashboard();
    $check(count($data['items'])===1 && $data['items'][$ref]['status']==='Pending');
    $check($data['items'][$ref]['pin']==='909092' && $data['items'][$ref]['slot']==='2');
    $check(!str_contains(json_encode($data,JSON_THROW_ON_ERROR),$row->version_hash));
    $deny(fn()=>$office->review(2,$office::reference($other),'accept',5));
    $deny(fn()=>$office->review(1,$ref,'sync',5));
    $deny(fn()=>$office->review(1,$ref,'accept',0));
    $deny(fn()=>$office->review(1,str_repeat('0',64),'accept',5));
    $check(!TerminalRegistry::$events);
    $office->review(1,$ref,'accept',5);
    $check($office->dashboard()['items'][$ref]['status']==='Accepted locally');
    $check(TerminalRegistry::$events[0]->actor===5);
    $deny(fn()=>$office->review(1,$ref,'reject',5));
    $check(!$office->approved(1,$row->version_hash));
    $office->review(1,$ref,'source',5);
    $check($office->approved(1,$row->version_hash));
    $check($office->dashboard()['items'][$ref]['status']==='Source approved');
    $deny(fn()=>$office->review(1,$ref,'source',5));
    $check(!$office->approved(2,$other->version_hash));
    $row->version_hash=str_repeat('B',64);
    $deny(fn()=>$office->review(1,$ref,'accept',5));
    $check(!$office->approved(1,$row->version_hash));
    $ref=$office::reference($row);
    $check($office->dashboard()['items'][$ref]['status']==='Pending');
    $office->review(1,$ref,'reject',5);
    $check($office->dashboard()['items'][$ref]['status']==='Rejected locally');
    $deny(fn()=>$office->review(1,$ref,'source',5));
    $check(!$office->approved(1,$row->version_hash));
    $row->is_valid=0;
    $deny(fn()=>$office->review(1,$office::reference($row),'accept',5));
    $check(count(TerminalRegistry::$events)===3 && count(TerminalRegistry::$receipts)===2);
    echo "$count office receipt checks passed.\n";
}
