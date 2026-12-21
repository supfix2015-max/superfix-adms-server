<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FingerprintInventory;
use App\Services\FingerprintTerminalInfo;
use App\Services\FingerprintReviewService;
use App\Services\FingerprintScan;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FingerprintInventoryController extends Controller
{
    public function __invoke(Request $request, FingerprintInventory $inventory, FingerprintScan $scan, FingerprintReviewService $review)
    {
        abort_unless(strcasecmp($request->getHost(),'at2.superfix.ae')===0,404);
        $actor=(int)$request->user()->getAuthIdentifier();
        $post=$request->isMethod('post');
        $action=$post ? $request->validate(['action'=>'required|in:collect,preview,preview_one,confirm,sync'])['action'] : '';
        $back=fn($message)=>redirect()->route('admin.biometrics.inventory')->with('fleet_status',$message);
        $canPreview=static fn($d)=>config('zkteco.fingerprint_review_dispatch')
            && config('zkteco.fingerprint_review_serial_only')
            && $d->status===\App\Models\Device::STATUS_ACTIVE
            && \App\Services\TerminalRegistry::preview($d->serial_number);
        if ($action==='preview_one') {
            $id=$request->validate(['device'=>'required|integer|min:1'])['device'];
            $device=$review->targets()->firstWhere('id',$id);
            abort_unless($device && $canPreview($device),403);
            return $back($scan->start($device,$actor,true,true)
                ? "Read queued for {$device->name}. Refresh to check progress."
                : "No read queued for {$device->name}. Current scan is protected or too recent.");
        }
        if (in_array($action,['collect','preview'],true)) {
            if (!config('zkteco.fingerprint_review_dispatch')) return $back('Fingerprint polling is disabled.');
            $count=0;
            foreach ($review->targets() as $device) {
                if (!\App\Services\TerminalRegistry::allows($device->serial_number,'preview')) continue;
                $count+=(int)$scan->start($device,$actor,$action==='preview');
            }
            return $back("Queued $count read requests. Refresh to see device responses.");
        }
        if ($action==='confirm') {
            $data=$request->validate(['device'=>'required|integer','wire'=>'required|integer','count'=>'required|integer|min:0']);
            $device=$review->targets()->firstWhere('id',$data['device']);
            abort_unless($device,404);
            $scan->confirm($device,(int)$data['wire'],(int)$data['count'],$actor);
            return $back('Terminal count verified.');
        }

        $data=$inventory->snapshot();
        $request->validate(['q'=>'nullable|string|max:80','from'=>'nullable|integer','to'=>'nullable|integer',
            'show'=>'nullable|in:all,missing,conflict,held,ready,unverified,reported','page'=>'nullable|integer|min:1']);
        $query=trim((string)$request->input('q'));
        $from=(int)$request->input('from');
        $to=(int)$request->input('to');
        $show=$request->input('show','all');
        $rows=collect($data['rows'])->filter(function ($r,$key) use ($query,$from,$to,$show,$data) {
            if ($query!=='' && mb_stripos($r['code'].' '.implode(' ',$r['identity']['names']),$query)===false) return false;
            if ($from && ($r['cells'][$from] ?? null)!=='Present') return false;
            if ($to && !in_array($to,$r['missing'],true)) return false;
            return match ($show) {
                'reported'=>in_array('Reported',$r['cells'],true) || in_array('Check version',$r['cells'],true),
                'missing'=>!empty($r['missing']),
                'conflict'=>$r['identity']['conflict'],
                'held'=>$r['reason']!=='',
                'ready'=>isset($data['plan'][$key]),
                'unverified'=>in_array('Unverified',$r['cells'],true),
                default=>true,
            };
        });
        $total=$rows->count();
        $page=max(1,(int)$request->input('page',1));
        $rows=$rows->forPage($page,25);
        $batch=array_intersect_key($data['plan'],$rows->all());
        $copies=0;
        foreach ($batch as &$entry) {
            if ($to) {
                $entry[5]=[$entry[5][array_search($to,$entry[3],true)]];
                $entry[3]=[$to];
            }
            $copies+=count($entry[3]);
        }
        unset($entry);
        $signature=hash_hmac('sha256',serialize([$actor,$batch]),config('app.key'));
        if ($action==='sync') {
            if (!$batch || !hash_equals($signature,(string)$request->input('signature'))) return $back('Inventory changed. Review the refreshed list.');
            $added=$held=0;
            foreach ($batch as [$id,$hash,$code,$targets,$name]) {
                try {
                    $added+=$review->decide($id,$hash,'approve',$targets,false,$actor,$code,$name);
                } catch (ValidationException) {
                    $held++;
                }
            }
            return $back("$added device decisions recorded. $held slots held for review. Check delivery status for acknowledgments and conflicts.");
        }
        $branches=[];
        foreach ($data['devices'] as $id=>$device) {
            $s=$data['scans'][$id];
            $branches[$id]=['name'=>$device->name,'received'=>empty($s['sent']) ? null
                : count($s['reported'] ?? [])+count($s['seen'] ?? [])];
        }
        $comparison=FingerprintTerminalInfo::compare($branches);
        return response()->view('admin.biometrics.inventory',array_merge($data,
            compact('comparison','canPreview','rows','query','from','to','show','page','total','copies','signature')))
            ->header('Cache-Control','private, no-store');
    }
}
