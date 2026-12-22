<?php
require_once __DIR__.'/../app/Services/HiliFingerprintCheck.php';
use App\Services\HiliFingerprintCheck as Check;
$a=str_repeat('A',64);
$b=str_repeat('B',64);
foreach ([[[],[],'Check office'],[[$a,$b],[$a],'Check office'],[[''],[$a],'Check office'],
    [[$a],[],'No copy'],[[$a],[$a],'Exact'],[[$a],[$b],'Different'],[[$a],[$a,$b],'Multiple']] as [$src,$dst,$expected]) {
    $result=Check::compare($src,$dst);
    if (!str_starts_with($result,$expected) || str_contains($result,$a)) throw new LogicException('Comparison failed');
}
echo "7 Hili comparison checks passed.\n";
