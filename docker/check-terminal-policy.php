<?php
use App\Services\TerminalPolicy as Policy;
require_once __DIR__.'/../app/Services/TerminalPolicy.php';
(function () {
    $check=static function ($pass) { if (!$pass) throw new RuntimeException('Device policy check failed'); };
    $check(Policy::valid('DEVICE-01') && !Policy::valid('bad serial') && !Policy::valid(str_repeat('x',65)));
    foreach (['pending','paused','rejected'] as $state) {
        $row=(object)['state'=>$state,'sync_out'=>true];
        $check(!Policy::admitted($row,true) && !Policy::allows($row,'sync_out'));
    }
    $check(Policy::admitted(null,true) && !Policy::admitted(null,false));
    $check(!Policy::admitted((object)['state'=>'inherited'],false));
    $row=(object)['state'=>'approved','attendance'=>1,'fingerprints'=>0,'last_contact'=>1000,'last_ip'=>'192.0.2.1'];
    $check(Policy::admitted($row,false) && Policy::allows($row,'attendance'));
    $check(!Policy::allows($row,'sync_out') && !Policy::allows($row,'fingerprints'));
    $check(Policy::change($row,'192.0.2.1',1010)===null);
    $check(Policy::change($row,'192.0.2.2',1120)==='rapid_ip_change');
    $check(Policy::change($row,'192.0.2.2',1121)==='ip_change');
    $proxy=['192.0.2.1'];
    $check(Policy::change($row,'192.0.2.2',1001,$proxy)==='forwarded_ip_baseline');
    $resolve=[\App\Services\FingerprintReviewService::class,'verifiedSourceIp'];
    $check($resolve('192.0.2.1','203.0.113.1, 198.51.100.2',$proxy)==='198.51.100.2');
    $check($resolve('192.0.2.1','',$proxy)===null);
    $check($resolve('192.0.2.1','invalid',$proxy)===null);
    $check($resolve('192.0.2.2','198.51.100.2',$proxy)==='192.0.2.2');
    echo "Terminal policy checks passed.\n";
})();
