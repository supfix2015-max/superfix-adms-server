<?php
use App\Services\FingerprintInventory as Inventory;
use App\Services\FingerprintScan as Scan;

foreach (['FingerprintScan','FingerprintInventory','DeviceEmployeeRegistrationService'] as $file) {
    require_once __DIR__ . "/../app/Services/" . $file . '.php';
}
$checks=0;
function checkFleet(bool $pass, string $label): void {
    global $checks;
    if (!$pass) throw new RuntimeException($label);
    $checks++;
}
$scan=['sent'=>time()-100,'last'=>time()-60,'invalid'=>false,'ack'=>'0','confirmed'=>7,'seen'=>['001:6'=>'ABC']];
checkFleet(Inventory::different(['Ali','Sam']),'Different names');
checkFleet(!Inventory::different(['Sam Jones',' sam  JONES ']),'Spacing and case');
checkFleet(!Scan::trusted('serial_only_unverified'),'Serial only');
checkFleet(Scan::trusted('token') && Scan::trusted('verified_ip'),'Bound sources');
checkFleet(!Scan::confirmable($scan,2),'Partial');
checkFleet(Scan::confirmable($scan,1),'Complete');
foreach (['invalid'=>true,'ack'=>null,'last'=>time(),'sent'=>time()-90000,'ack_error'=>'-1'] as $field=>$value) {
    checkFleet(!Scan::confirmable(array_replace($scan,[($field==='ack_error'?'ack':$field)=>$value]),1),$field);
}
checkFleet(Inventory::status([],'001:7',null,null)==='Unverified','Offline');
checkFleet(Inventory::status($scan,'001:7',null,null)==='Missing','Missing slot');
checkFleet(Inventory::status($scan,'001:6','ABC',null)==='Present','Verified');
checkFleet(Inventory::status($scan,'001:6','DEF',null)==='Stored','Changed');
checkFleet(Inventory::status($scan,'001:6',null,null)==='Check','Inconsistent snapshot');
checkFleet(Inventory::status($scan,'001:7',null,'unknown')==='unknown','Timeout never retries');
checkFleet(Inventory::status($scan,'001:7',null,'done')==='done','ACK is separate');
checkFleet(Inventory::status($scan,'001:7','',null)==='Invalid','Invalid slot');
$legacy=$scan+['mode'=>'serial_only_unverified','reported'=>['001:6'=>'ABC'],'preview'=>true];
checkFleet(!Scan::permitsRead($scan,'serial_only_unverified'),'Existing queued request stays strict');
checkFleet(Scan::permitsRead($legacy,'serial_only_unverified'),'Opted-in preliminary request');
checkFleet(!Scan::permitsRead($legacy,null),'Denied poll');
checkFleet(!Scan::permitsRead($legacy,'unknown'),'Unknown poll');
checkFleet(!Scan::confirmable($legacy,1),'Cannot confirm preliminary result');
checkFleet(Inventory::status($legacy,'001:6',null,null)==='Reported','Reported slot');
checkFleet(Inventory::status($legacy,'001:6','DEF',null)==='Check version','Preliminary mismatch');
checkFleet(Inventory::status($legacy,'001:7',null,null)==='Unverified','No preliminary gap');
checkFleet(Scan::windowOpen($legacy),'Preliminary capture');
checkFleet(!Scan::windowOpen(array_replace($legacy,['sent'=>time()-1000])),'Late response');
checkFleet(Scan::label(['sent'=>0,'hold'=>'serial_not_allowlisted'])==='serial_not_allowlisted','Reason');
echo "$checks inventory checks passed\n";
