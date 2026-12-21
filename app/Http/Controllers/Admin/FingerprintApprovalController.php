<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DeviceEmployeeRegistrationService;
use App\Services\FingerprintApproval as Policy;
use App\Services\FingerprintInventory;
use App\Services\FingerprintReport;
use App\Services\FingerprintReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FingerprintApprovalController extends Controller
{
    public function __invoke(Request $request,FingerprintInventory $inventory,DeviceEmployeeRegistrationService $registrations,FingerprintReviewService $review)
    {
        abort_unless(strcasecmp($request->getHost(),'at2.superfix.ae')===0,404);
        $actor=(int)$request->user()->getAuthIdentifier();
        $route='admin.biometrics.approvals';
        $back=fn($message)=>redirect()->route($route)->with('approval_status',$message);
        $action='';
        if ($request->isMethod('post')) {
            $action=$request->validate(['action'=>'required|in:approve,reject,sync','confirm'=>'required|accepted'])['action'];
            if ($action!=='sync') {
                $p=$request->validate(['registration'=>'required|integer|min:1','stamp'=>'required|string|size:64']);
                $id=(int)$p['registration'];
                if ($action==='approve') {
                    $registrations->approve($id,$actor,$p['stamp']);
                    $result=$registrations->rows()->where('id',$id)->value('state');
                    return $back("Registration result: $result. No device commands queued.");
                }
                $registrations->reject($id,$actor,$p['stamp']);
                return $back('Request rejected. Delivery is held for this badge. No terminal data was removed.');
            }
        }
        $request->validate(['to'=>'nullable|integer|min:1','q'=>'nullable|string|max:80','page'=>'nullable|integer|min:1']);
        $to=(int)$request->input('to');
        $q=trim((string)$request->input('q'));
        $page=max(1,(int)$request->input('page',1));
        $live=$inventory->snapshot();
        $devices=$live['devices'];
        abort_if($to && !$devices->has($to),422);
        $batch=[];
        foreach ($live['plan'] as $key=>$entry) {
            if ($q!=='' && mb_stripos($entry[2].' '.$entry[4],$q)===false) continue;
            if ($to) {
                $position=array_search($to,$entry[3],true);
                if ($position===false) continue;
                $entry[3]=[$to];
                $entry[5]=[$entry[5][$position]];
            }
            $batch[$key]=$entry;
        }
        $ready=count($batch);
        $batch=array_slice($batch,($page-1)*20,20,true);
        $stamp=Policy::stamp($actor,'sync',$batch);
        if ($action==='sync') {
            $p=$request->validate(['stamp'=>'required|string|size:64','slots'=>'required|array|min:1|max:20',
                'slots.*'=>'required|string|distinct|regex:/^[0-9]{1,32}:[0-9]$/D']);
            if (!hash_equals($stamp,$p['stamp']) || array_diff($p['slots'],array_keys($batch))) {
                return $back('Selection changed. Review the current devices and slots.');
            }
            $added=$held=0;
            foreach ($p['slots'] as $key) {
                [$id,$hash,$code,$targets,$name]=$batch[$key];
                try {
                    $added+=$review->decide($id,$hash,'approve',$targets,false,$actor,$code,$name);
                } catch (ValidationException) {
                    $held++;
                }
            }
            return $back("$added target decisions recorded. $held slots held. Check delivery status for conflicts and acknowledgments.");
        }
        $report=FingerprintReport::load();
        $pending=$registrations->rows()->where('state','pending')->orderBy('id')
            ->get(['id','employee_code','incoming_name','device_id']);
        $stats=[];
        foreach ($report['slots'] ?? [] as $key=>$copies) {
            [$code,$slot]=explode(':',$key);
            $stats[$code]['slots'][]=$slot;
            $stats[$code]['gaps']=($stats[$code]['gaps'] ?? 0)+count($report['branches'])-count($copies);
            if (Policy::disputed($report,$key)) $stats[$code]['conflicts'][]=$slot;
        }
        $identities=$inventory->identities(array_merge(array_keys($stats),$pending->pluck('employee_code')->all(),config('fingerprint_approvals.excluded',[])));
        $holds=[];
        foreach (array_unique(array_merge(array_keys($stats),config('fingerprint_approvals.excluded',[]))) as $code) {
            $identity=$identities[$code] ?? [];
            $reason=Policy::reason((string)$code,$identity);
            if ($reason==='' && empty($stats[$code]['conflicts'])) continue;
            $holds[$code]=['reason'=>$reason,'names'=>$identity['names'] ?? [],'conflict'=>$identity['conflict'] ?? false];
        }
        foreach ($pending as $r) {
            $code=(string)$r->employee_code;
            $r->issue=Policy::registrationIssue($code,$r->incoming_name,$identities[$code] ?? []);
            if (!$devices->has($r->device_id)) $r->issue='Unregistered device';
            $r->stamp=Policy::stamp($actor,'registration',[(int)$r->id,(int)$r->device_id,$code,(string)$r->incoming_name]);
        }
        $confirmed=count(array_filter($live['scans'],fn($s)=>!empty($s['confirmed'])));
        $queue=DB::connection('sqlsrv')->table(FingerprintReviewService::TABLE)
            ->select('state')->selectRaw('COUNT_BIG(*) AS total')->groupBy('state')->pluck('total','state');
        return response()->view('admin.biometrics.approvals',compact('pending','stats','holds','devices','queue',
            'confirmed','batch','stamp','ready','page','q','to','report'))->header('Cache-Control','private, no-store');
    }
}
