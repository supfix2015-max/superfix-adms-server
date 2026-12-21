<?php
namespace App\Models {
    class Device {
        static function query(){return new self;}
        function whereIntegerInRaw($key,$ids){return $this;}
        function get($fields){return $this;}
        function keyBy($key){return new class {
            function get($id){
                return (object)['name'=>'Branch '.$id,'raw_config'=>['INFO'=>'v,12,23,9,private,10']];
            }
        };}
    }
}
namespace App\Services {
    require __DIR__.'/../app/Services/FingerprintTerminalInfo.php';
    function check($ok){if (!$ok) throw new \Exception('Terminal comparison failed');}
    check(FingerprintTerminalInfo::parse(['Info'=>'v,5,0,2,hidden,10'])===['users'=>5,'prints'=>0,'algorithm'=>10]);
    foreach ([null,[],false,'v,8','v,8,-1','v,8,1x'] as $value) {
        check(FingerprintTerminalInfo::parse(['info'=>$value])['prints']===null);
    }
    $branches=[];
    foreach ([1=>23,2=>21,3=>24,4=>null] as $id=>$n) $branches[$id]=['name'=>'Branch '.$id,'received'=>$n];
    $branches[5]=['name'=>'Renamed','received'=>23];
    $r=FingerprintTerminalInfo::compare($branches);
    check($r['matched']===1 && $r['different']===2 && $r['unknown']===2);
    check(array_column($r['rows'],'delta')===[0,2,-1,null,null]);
    echo "Terminal comparison passed\n";
}
