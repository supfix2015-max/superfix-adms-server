<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\EmployeeEnrollment;
use App\Services\EnrollmentProtocol;
use App\Services\OfficeEnrollmentTest;
use App\Services\FingerprintHttpDelivery;
use App\Services\FingerprintReviewService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class EmployeeEnrollmentController extends Controller
{
    public function __invoke(Request $request,EmployeeEnrollment $service,FingerprintReviewService $review)
    {
        abort_unless(strcasecmp($request->getHost(),'at2.superfix.ae')===0,404);
        $actor=(int)$request->user()->getAuthIdentifier();
        $ready=$service->ready();
        $branches=$review->targets()->keyBy('id');
        $devices=$service->sources($branches);
        $terminal=$devices->firstWhere('serial_number',EmployeeEnrollment::OFFICE_SERIAL);
        $test=app(OfficeEnrollmentTest::class);
        $route='admin.biometrics.enrollment';
        if ($request->isMethod('post')) {
            abort_unless($ready,409);
            $action=$request->validate(['action'=>'required|in:start,resume,approve,add_finger,cancel,restore,retry_branches,office_test,office_cancel','confirm'=>'accepted'])['action'];
            try {
                if ($action==='office_test' || $action==='office_cancel') {
                    abort_unless($terminal,404);
                    if ($action==='office_cancel') {
                        $test->cancel();
                    } else {
                        $pin=$request->input('test_pin');
                        $test->start($terminal,$actor,$service,is_string($pin)?$pin:'');
                        logger()->info('Office test requested',['actor'=>$actor,'device_id'=>$terminal->id]);
                    }
                    return redirect()->route($route);
                }
                if ($action==='approve') {
                    $data=$request->validate(['job'=>'required|integer|min:1','stamp'=>'required|string|size:64','only'=>'nullable|integer|min:1']);
                    $count=$service->approve((int)$data['job'],$actor,$data['stamp'],isset($data['only'])?(int)$data['only']:null);
                    return redirect()->route($route,['job'=>$data['job']])->with('success',
                        "$count branches queued. Follow them below.");
                }
                if ($action==='cancel') {
                    $job=(int)$request->validate(['job'=>'required|integer|min:1'])['job'];
                    $service->cancel($job);
                    logger()->info('Enrollment request cancelled',['actor'=>$actor,'job'=>$job]);
                    return redirect()->route($route,['job'=>$job]);
                }
                if ($action==='retry_branches') {
                    $job=$service->jobs()->where('id',$request->validate(['job'=>'required|integer|min:1'])['job'])->where('state','received')->firstOrFail();
                    $n=app(FingerprintHttpDelivery::class)->retryBranches((int)$job->source_id,(int)$job->device_id,$actor);
                    return redirect()->route($route,['job'=>$job->id])->with('success',"$n branches queued again.");
                }
                if ($action==='restore') {
                    $job=$service->jobs()->where('id',$request->validate(['job'=>'required|integer|min:1'])['job'])->where('state','received')->firstOrFail();
                    app(FingerprintHttpDelivery::class)->queueRestore((int)$job->source_id,$actor);
                    return redirect()->route($route,['job'=>$job->id])->with('success','Queued. Follow the steps below at the terminal.');
                }
                if ($action==='add_finger') {
                    $data=$request->validate(['badge'=>['required','string','regex:/^[1-9][0-9]{0,23}$/D'],'person'=>'required|string|max:40',
                        'device'=>'required|integer|min:1','finger'=>'required|integer|between:0,9']);
                    $device=$devices->get($data['device']);
                    abort_unless($device,404);
                    $id=$service->addFinger($device,$data['badge'],$data['person'],(int)$data['finger'],$actor);
                    return redirect()->route($route,['job'=>$id])->with('success','Request queued. The terminal opens the prompt at its next contact.');
                }
                if ($action==='resume') {
                    $job=$service->jobs()->where('id',$request->validate(['job'=>'required|integer|min:1'])['job'])->firstOrFail();
                    $data=['badge'=>$job->badge,'name'=>$job->employee_name,'device'=>$job->device_id,'finger'=>$job->finger];
                } else {
                    $data=$request->validate(['badge'=>['required','string','regex:/^[1-9][0-9]{0,23}$/D'],
                        'name'=>['required','string','max:40','regex:/^[A-Za-z0-9 ._-]+$/D','regex:/[A-Za-z]/'],
                        'device'=>'required|integer|min:1','finger'=>'required|integer|between:0,9']);
                }
                $device=$devices->get($data['device']);
                abort_unless($device,404);
                $id=$service->start($device,$data['badge'],trim(preg_replace('/ +/',' ',$data['name'])),
                    (int)$data['finger'],$actor,isset($job)?(int)$job->id:null);
                return redirect()->route($route,['job'=>$id])->with('success','Employee verified in both directories. Enrollment queued.');
            } catch (ValidationException $e) {
                throw $e;
            } catch (\Illuminate\Database\QueryException $e) {
                logger()->warning('Office enrollment database failure',['number'=>(int)($e->errorInfo[1] ?? 0)]);
                return redirect()->route($route)->with('error','Database operation could not be confirmed. Review recent requests and both directories before retrying.');
            }
        }
        $request->validate(['job'=>'nullable|integer|min:1','lookup'=>['nullable','string','regex:/^[1-9][0-9]{0,23}$/D']]);
        $lookup=$ready?(string)$request->input('lookup',''):'';
        $person=$lookup!==''?$service->lookup($lookup):null;
        $recent=$ready?$service->jobs()->latest('id')->limit(15)->get():collect();
        $job=$ready && $request->filled('job')?$service->jobs()->where('id',$request->input('job'))->firstOrFail():$recent->first();
        $state=$job?->state;
        if ($job && in_array($state,EnrollmentProtocol::ACTIVE,true)
            && time()-$job->created_epoch>=EnrollmentProtocol::TTL) $state='expired';
        $active=in_array($state,EnrollmentProtocol::ACTIVE,true);
        $trial=$terminal?$test->status():null;
        $testPin=null;
        if ($ready && $terminal && !EmployeeEnrollment::enabled($terminal)
            && (!$trial || time()>=$trial['until']+240)) {
            try { $testPin=$test->candidate($service); }
            catch (\Throwable) { logger()->warning('Office test number check unavailable'); }
        }
        $online=$devices->filter(fn($d)=>$service->online($d));
        $plain=(bool)config('zkteco.enrollment_http',false);
        $targets=$job?$service->destinations($job,$branches):[];
        $stamp=$targets?$service->stamp($actor,$job,$targets):'';
        $restore=$state==='received' && $job->source_id && FingerprintHttpDelivery::restores($job->serial)
            ? app(FingerprintHttpDelivery::class)->restoreStatus((int)$job->source_id,(int)$job->device_id) : null;
        $progress=$state==='received' && $job->source_id ? app(FingerprintHttpDelivery::class)->branches((int)$job->source_id,(int)$job->device_id) : [];
        return response()->view('admin.biometrics.enrollment',compact('lookup','person','plain','testPin','trial','terminal','ready','branches','devices','recent','job','state','active','online','targets','stamp','restore','progress'))
            ->header('Cache-Control','private, no-store');
    }
}
