<?php
use App\Services\FingerprintReport;
require_once __DIR__.'/../app/Services/FingerprintReport.php';

$devices=[];
for ($id=1;$id<=5;$id++) {
    $slots=[];
    for ($slot=0;$slot<12;$slot++) {
        $key=sprintf('%05d:%d',$slot%8,intdiv($slot,8));
        if ($slot<2 && $id>($slot<1?3:2)) continue;
        if ($slot>=2 && $id===($slot%5)+1) continue;
        $slots[$key]=($slot<2 && $id===2?'variant':'fixture').$key;
    }
    $devices[]=['device'=>$id,'name'=>"Demo $id",'last'=>100,'ack'=>'0','slots'=>$slots];
}
$summary=['terminals'=>5,'copies'=>45,'badges'=>8,'slots'=>12,'conflicts'=>2,
    'potential_gaps'=>15,'conflict_gaps'=>5,'other_gaps'=>10];
$index=FingerprintReport::build($devices,$summary,'fixture-digest');
if ($index['slots']['00000:0']!==[1=>1,2=>2,3=>1] || str_contains(json_encode($index),'variant00000')) {
    throw new RuntimeException('Version labels or projection incorrect');
}
$devices[0]['device']=2;
try {
    FingerprintReport::build($devices,$summary,'fixture-digest');
    throw new LogicException('Accepted duplicate terminal');
} catch (RuntimeException $expected) {}
echo "Synthetic comparison OK\n";
