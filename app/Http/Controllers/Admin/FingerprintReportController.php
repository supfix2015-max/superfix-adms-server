<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FingerprintInventory;
use App\Services\FingerprintTerminalInfo;
use App\Services\FingerprintReport;
use App\Services\FingerprintApproval;
use Illuminate\Http\Request;

final class FingerprintReportController extends Controller
{
    public function __invoke(Request $request, FingerprintInventory $inventory)
    {
        abort_unless(strcasecmp($request->getHost(),'at2.superfix.ae')===0,404);
        $request->validate(['q'=>'nullable|string|max:80','from'=>'nullable|integer','to'=>'nullable|integer',
            'show'=>'nullable|in:all,versions,names,gaps,held','page'=>'nullable|integer|min:1']);
        $report=FingerprintReport::load();
        $comparison=$report ? FingerprintTerminalInfo::compare($report['branches']) : null;
        $rows=[];
        $nameConflicts=$unresolved=0;
        if ($report) {
            $codes=array_map(fn($key)=>explode(':',$key,2)[0],array_keys($report['slots']));
            $identities=$inventory->identities($codes);
            $totals=array_count_values($codes);
            foreach ($totals as $badge=>$count) {
                if (!empty($identities[$badge]['conflict'])) $nameConflicts++;
                if (FingerprintApproval::excluded((string)$badge) || ($identities[$badge]['hold'] ?? true)) $unresolved++;
            }
            $q=trim((string)$request->input('q'));
            $from=(int)$request->input('from');
            $to=(int)$request->input('to');
            foreach ([$from,$to] as $id) abort_if($id && !isset($report['branches'][$id]),422);
            foreach ($report['slots'] as $key=>$copies) {
                [$code,$slot]=explode(':',$key,2);
                $identity=$identities[$code] ?? ['names'=>[],'conflict'=>false,'hold'=>true];
                $versions=count(array_unique($copies));
                $gaps=count($report['branches'])-count($copies);
                $flags=[];
                if ($versions>1) $flags[]='Template conflict';
                $reason=FingerprintApproval::reason($code,$identity);
                if ($reason!=='') $flags[]=$reason;
                if ($from && !isset($copies[$from])) continue;
                if ($to && isset($copies[$to])) continue;
                if ($q!=='' && mb_stripos($code.' '.implode(' ',$identity['names']),$q)===false) continue;
                if (!match ($request->input('show')) {
                    'versions'=>$versions>1,'names'=>$identity['conflict'],'gaps'=>$gaps>0,'held'=>!empty($flags),default=>true,
                }) continue;
                $rows[]=compact('code','slot','copies','identity','versions','gaps','flags')+['total'=>$totals[$code]];
            }
        }
        $total=count($rows);
        $page=max(1,(int)$request->input('page',1));
        $rows=array_slice($rows,($page-1)*30,30);
        return response()->view('admin.biometrics.report',compact('report','comparison','rows','total','page','nameConflicts','unresolved'))
            ->header('Cache-Control','private, no-store');
    }
}
