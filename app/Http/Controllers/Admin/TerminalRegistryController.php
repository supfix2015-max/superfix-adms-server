<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\EmployeeEnrollment;
use App\Services\FingerprintReviewService;
use App\Services\FingerprintTerminalInfo;
use App\Services\TerminalPolicy;
use App\Services\TerminalRegistry as Registry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TerminalRegistryController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless(strcasecmp($request->getHost(),'at2.superfix.ae')===0,404);
        $ready=Registry::ready();
        if ($request->isMethod('post')) {
            $data=$request->validate([
                'action'=>'required|in:register,approve,pause,reject','serial'=>'required|string|max:64',
                'branch'=>'required_if:action,register,approve|nullable|string|max:120',
                'model'=>'nullable|string|max:60','revision'=>'required|integer|min:0',
                'rights'=>'nullable|array|max:5','rights.*'=>['string','distinct',Rule::in(TerminalPolicy::RIGHTS)],
                'confirm'=>'accepted',
            ]);
            try {
                Registry::update($data,(int)$request->user()->getAuthIdentifier());
            } catch (\Illuminate\Database\QueryException) {
                return back()->with('error','Could not save the registry. Check permissions or a concurrent serial change.');
            }
            return redirect()->route('admin.biometrics.devices',['serial'=>$data['serial']])
                ->with('success','Registry updated. No device command was issued.');
        }
        $request->validate(['serial'=>'nullable|string|max:64','q'=>'nullable|string|max:100',
            'filter'=>'nullable|in:all,pending,alerts,offline,approved,paused,rejected,inherited']);
        $legacy=DB::connection('legacy_sqlsrv')->table('dbo.Device')->pluck('DeviceSerialNumber')
            ->map(fn($s)=>trim((string)$s))->all();
        $devices=Device::query()->get(['id','name','serial_number','device_type','status','last_seen','last_heartbeat','raw_config'])
            ->keyBy('serial_number');
        $registry=$ready?Registry::rows()->get()->keyBy('serial'):collect();
        $rows=[];
        $stats=['all'=>0,'pending'=>0,'alerts'=>0,'offline'=>0];
        $selected=null;
        $q=trim((string)$request->input('q'));
        $filter=$request->input('filter','all') ?: 'all';
        foreach ($registry->keys()->merge($devices->keys())->map(fn($v)=>(string)$v)->uniqueStrict() as $serial) {
            if ($serial==='') continue;
            $row=$registry->get($serial);
            $d=$devices->get($serial);
            $original=in_array($serial,$legacy,true);
            $inherited=$original && config('adms_pilot.allow_historical') || in_array($serial,config('adms_pilot.serials',[]),true);
            $state=$row?->state ?? ($inherited?'inherited':'pending');
            $branch=$row?->branch ?: ($d?->name ?? '');
            $model=$row?->model ?: ($d?->device_type ?? '');
            $push=\App\Services\PushDiagnostics::display((array)$d?->raw_config);
            $info=FingerprintTerminalInfo::parse((array)$d?->raw_config);
            $rights=Registry::defaults($serial,$row,$inherited);
            $alert=$row?->overlap_at && time()-(int)$row->overlap_at<86400;
            $online=$d && $d->isOnline() && in_array($state,['approved','inherited'],true);
            $stats['all']++;
            if ($state==='pending') $stats['pending']++;
            if ($alert) $stats['alerts']++;
            if (!$online) $stats['offline']++;
            $item=compact('serial','row','d','state','original','branch','model','info','push','rights','alert','online');
            if ($serial===$request->input('serial')) $selected=$item;
            if ($q!=='' && mb_stripos("$serial $branch $model",$q)===false) continue;
            if ($filter!=='all' && $state!==$filter && !($filter==='alerts' && $alert) && !($filter==='offline' && !$online)) continue;
            $rows[]=$item;
        }
        usort($rows,fn($a,$b)=>[$a['state']!=='pending',!$a['alert'],$a['branch'],$a['serial']]
            <=>[$b['state']!=='pending',!$b['alert'],$b['branch'],$b['serial']]);
        $events=$commands=null;
        if ($selected && $ready) {
            $sn=$selected['serial'];
            $events=Registry::db()->table(Registry::EVENTS)->where('serial',$sn)->latest('id')
                ->paginate(15,['*'],'events')->withQueryString();
            $enrollments=Registry::db()->table(EmployeeEnrollment::TABLE)->where('serial',$sn)
                ->selectRaw("id, 'Enrollment' AS kind,badge,finger,state,created_by AS actor,updated_at");
            $sync=Registry::db()->table(FingerprintReviewService::TABLE)->where('target_serial',$sn)
                ->selectRaw("id, 'Sync' AS kind,employee_code AS badge,finger_slot AS finger,state,approved_by AS actor,updated_at");
            $commands=Registry::db()->query()->fromSub($enrollments->unionAll($sync),'history')
                ->orderByDesc('updated_at')->orderByDesc('id')->orderBy('kind')
                ->paginate(15,['*'],'commands')->withQueryString();
        }
        return response()->view('admin.biometrics.devices',compact('ready','rows','selected','stats','q','filter','commands','events'))
            ->header('Cache-Control','private, no-store');
    }
}
