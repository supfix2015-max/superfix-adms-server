<?php
// Standalone contract test. No database, device traffic or actual employee records.
namespace App\Models {
    final class Device {
        const STATUS_ACTIVE='active', STATUS_OFFLINE='offline';
        public static array $rows=[];
        public function __construct(public int $id, public string $serial_number, public string $status='active') {}
        public static function query() { return new \Tests\Records(self::$rows); }
    }
}
namespace Tests {
    final class Records {
        public function __construct(public array $rows) {}
        public function where($field,$value) { return $this->whereIn($field,[$value]); }
        public function whereIn($field,$values) {
            return new self(array_filter($this->rows,fn($item)=>in_array($item->$field,$values,true)));
        }
        public function limit($count) { return new self(array_slice($this->rows,0,$count)); }
        public function get($key) {
            if (!is_array($key)) return $this->rows[$key]??null;
            if (!in_array('raw_config',$key,true)) throw new \LogicException('Office poll metadata missing');
            return $this;
        }
        public function count() { return count($this->rows); }
        public function first() { return array_values($this->rows)[0]??null; }
        public function keyBy($key) {
            $out=new self([]);
            foreach($this->rows as $item) $out->put($item->$key,$item);
            return $out;
        }
        public function put($id,$item) { $this->rows[$id]=$item; }
    }
}
namespace App\Services {
    use App\Models\Device;
    use Tests\Records;
    function config($key,$fallback=null) { return $GLOBALS['settings'][$key]??$fallback; }
    require_once __DIR__.'/../app/Services/EmployeeEnrollment.php';
    $service=(new \ReflectionClass(EmployeeEnrollment::class))->newInstanceWithoutConstructor();
    $branch=new Device(1,'BRANCH');
    $office=new Device(2,'BZD5261200843');
    $other=new Device(3,'OTHER');
    $branches=new Records([1=>$branch]);
    $check=static function($ok) { if (!$ok) throw new \RuntimeException('Source assertion failed'); };
    Device::$rows=[$office,$other];
    $result=$service->sources($branches);
    $check($result->get(2)===$office && $result->get(1)===$branch && !$result->get(3));
    $check($branches->count()===1 && !$branches->get(2));
    $check(!$service->online($office));
    $GLOBALS['settings']=['zkteco.enrollment_dispatch'=>true,'zkteco.enrollment_serials'=>['BRANCH']];
    $check(!EmployeeEnrollment::enabled($office));
    $check($service->sources($result)->count()===2);
    foreach ([[],[$other],[$office,clone $office],[new Device(2,$office->serial_number,'inactive')]] as $rows) {
        Device::$rows=$rows;
        $check($service->sources($branches)->count()===1);
    }
    echo "Enrollment source checks passed.\n";
}
