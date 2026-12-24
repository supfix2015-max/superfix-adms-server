@extends('admin.layout')
@section('title','Employee Enrollment')
@section('page_title','Employee Enrollment')
@section('page_subtitle','Choose an employee, a terminal and a finger. The terminal then asks for the finger.')
@section('content')
@php
    $labels=[
        'setup'=>'Stopped before anything was sent to the terminal', 'queue_user'=>'Waiting for the terminal to request the employee',
        'user_sent'=>'Employee sent · waiting for acknowledgment', 'queue_finger'=>'Employee accepted · waiting for next poll',
        'finger_sent'=>'Place the selected finger on the scanner when prompted',
        'await_upload'=>'Command accepted · waiting for the fingerprint upload',
        'await_ack'=>'Fingerprint received · waiting for device acknowledgment',
        'received'=>'Fingerprint received and acknowledged', 'held'=>'Held for review · check identity, device and existing fingers',
        'cancelled'=>'Cancelled · a finger that still arrives is stored for review',
        'failed'=>'The terminal reported that this did not succeed. Check that the employee exists on it, then try again', 'expired'=>'Timed out · check the device and inbox before taking further action',
    ];
@endphp
<div class="d-flex flex-wrap gap-3 mb-3 align-items-center">
    <strong>{{ $online->count() }} / {{ $devices->count() }} terminals ready</strong>
    <a href="{{ request()->fullUrl() }}">Refresh</a>
    <a href="{{ route('admin.dashboard') }}#fingerprint-inbox">New fingerprints</a>
    <a href="{{ route('admin.biometrics.review',['tab'=>'sync']) }}">Delivery status</a>
</div>
@if($terminal && $ready && !\App\Services\EmployeeEnrollment::enabled($terminal))
<section class="card mb-3" id="office-test">
  <div class="card-body">
    <h5>Office UA300 · One-time test</h5>
    <p>{{ $terminal->name }} · {{ $terminal->serial_number }} · FID 2 · No overwrite</p>
    @error('office_test')<div class="alert alert-warning">{{ $message }}</div>@enderror
    @if($trial)
      <div role="status" class="alert alert-info">
        Previous request · TEST {{ $trial['pin'] }} · {{ strtoupper($trial['state']) }}
        @if($trial['code']!==null) · Return {{ $trial['code'] }} @endif
        @if($trial['upload']) · Matching upload observed @endif
        @if($trial['state']==='waiting') · Waiting for the next poll (up to 120 seconds) @endif
        @if($trial['state']==='sent') · Check the scanner. No automatic resend. @endif
        @if($trial['state']==='reply' && !$trial['upload']) · Reply only. Check the scanner. @endif
        @if($trial['upload']) <a href="{{ route('admin.dashboard') }}#office-receipts">Review saved fingerprints</a> @endif
        @if($trial['state']==='unconfirmed') · Check the terminal before retrying. @endif
      </div>
    @endif
    @if(($trial['state']??null)==='waiting')
      <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
        @csrf
        <input type="hidden" name="confirm" value="1">
        <button class="btn btn-outline-secondary" name="action" value="office_cancel">Cancel pending test</button>
      </form>
    @elseif(!$trial || time()>=$trial['until']+240)
      @if($testPin)
      <p class="fs-5">Office test ID <strong>{{ $testPin }}</strong> · TEST</p>
      <p>Verify this ID is unused on the scanner before creating the local test account.
        Leave any other accounts untouched.</p>
      <p>Only use an empty, local test account. This opens the scanner prompt without creating an employee.
        HTTP is unverified. Cancel at the scanner before touching it to avoid uploading a fingerprint over HTTP.</p>
      <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
        @csrf
        <label class="d-block mb-2"><input type="checkbox" required name="confirm" value="1">
          I am at the office scanner and verified that {{ $testPin }} is a local test user with no fingerprints or access privileges.</label>
        <input type="hidden" name="test_pin" value="{{ $testPin }}">
        <button name="action" value="office_test" class="btn btn-primary">Send Office Test</button>
      </form>
      @else
      <div class="alert alert-warning">No free test number could be confirmed. Do not delete or overwrite any fingerprints.</div>
      @endif
    @else
      <small>Manual retry available six minutes after the previous request. Refresh to check.</small>
    @endif
  </div>
</section>
@endif
@if(!$ready)
<div class="alert alert-warning">Setup required. The database administrator must install database/sql/employee_enrollments.sql.</div>
@endif
@if(!config('zkteco.enrollment_dispatch') || !config('zkteco.enrollment_serials'))
<div class="alert alert-warning">Employee registration is disabled. Configure the enrollment permission and terminal allowlist. General device commands can stay off.</div>
@elseif($online->isEmpty())
<div class="alert alert-info">{{ $plain ? 'Waiting for the next contact from an allowed terminal. This usually takes less than a minute.' : 'Waiting for an allowed device to poll over HTTPS with a valid device token or verified branch address. Serial previews cannot start enrollment.' }}</div>
@endif
@foreach($devices as $source)
@if(!$branches->has($source->id))
<div class="alert alert-info">
    {{ $source->name }} · Last contact (UTC) {{ $source->last_seen?->copy()->utc()->format('Y-m-d H:i:s') ?? 'unknown' }}.
    Office enrollment and fingerprint source. Review each saved version on the dashboard. No automatic distribution.
</div>
@endif
@endforeach
<div class="row g-3">
<section class="col-lg-5">
<div class="card p-3 mb-3" id="existing-employee">
    <h5>Existing employee · add a finger</h5>
    <form method="get" action="{{ route('admin.biometrics.enrollment') }}" class="d-flex gap-2 mt-2">
        <input class="form-control" name="lookup" aria-label="Employee ID" placeholder="Employee ID" required inputmode="numeric" pattern="[1-9][0-9]{0,23}" value="{{ $lookup }}">
        <button class="btn btn-outline-primary">Find</button>
    </form>
    @if($lookup!=='' && !$person)
        <div class="alert alert-warning mt-3 mb-0">No directory record for {{ $lookup }}. Use the new employee form below.</div>
    @elseif($person)
        <div class="mt-3"><strong>{{ $person['badge'] }} · {{ $person['name'] }}</strong><br>
            <small>Fingers already stored: {{ $person['used'] ? implode(', ',$person['used']) : 'none' }}</small></div>
        @if($person['issue']!=='')
        <div class="alert alert-warning mt-2 mb-0">{{ $person['issue'] }}. Resolve this in the approval center first.</div>
        @elseif(!$person['free'])
        <div class="alert alert-warning mt-2 mb-0">All ten finger slots are already stored. Nothing is replaced from here.</div>
        @else
        <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
            @csrf
            <input type="hidden" name="badge" value="{{ $person['badge'] }}">
            <input type="hidden" name="person" value="{{ $person['label'] }}">
            <label class="form-label mt-3" for="existing-terminal">Terminal where the employee is standing</label>
            <select class="form-select" name="device" id="existing-terminal" required>
                <option value="">Choose a terminal</option>
                @foreach($devices as $d)
                <option value="{{ $d->id }}" @disabled(!$online->has($d->id))>{{ $d->name }} · {{ $d->serial_number }}{{ $online->has($d->id) ? '' : ' · not ready' }}</option>
                @endforeach
            </select>
            <label class="form-label mt-3" for="existing-finger">Finger slot</label>
            <select class="form-select" name="finger" id="existing-finger" required>
                @foreach($person['free'] as $finger)<option value="{{ $finger }}">FID {{ $finger }}</option>@endforeach
            </select>
            <label class="d-block my-3"><input type="checkbox" required name="confirm" value="1"> This is the right person and they are at the terminal.</label>
            <button class="btn btn-primary" name="action" value="add_finger" @disabled($online->isEmpty())>Ask for the finger</button>
            <p class="small mt-2 mb-0">The employee must already exist on that terminal. Stored fingers, names and privileges are not changed.</p>
        </form>
        @endif
    @endif
</div>
<div class="card p-3">
    <h5>New employee</h5>
    <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
        @csrf
        <label class="form-label mt-2" for="badge">Employee ID / device PIN</label>
        <input class="form-control" id="badge" name="badge" required inputmode="numeric" pattern="[1-9][0-9]{0,23}" value="{{ old('badge') }}">
        <label class="form-label mt-3" for="employee-name">Full name as shown in HR</label>
        <input class="form-control" id="employee-name" name="name" required maxlength="40" value="{{ old('name') }}">
        <small>Up to 40 Latin characters, digits, spaces, dots, hyphens or underscores.</small>
        <label class="form-label d-block mt-3" for="terminal">Branch / device</label>
        <select class="form-select" name="device" id="terminal" required>
            <option value="">Choose a terminal</option>
            @foreach($devices as $d)
            <option value="{{ $d->id }}" @disabled(!$online->has($d->id)) @selected(old('device')==$d->id)>
                {{ $d->name }} · {{ $d->serial_number }} {{ $branches->has($d->id) ? '' : '· enrollment and source' }}
                @if(!$online->has($d->id))
                    @if(!config('zkteco.enrollment_dispatch')) · enrollment disabled
                    @elseif(!in_array($d->serial_number,config('zkteco.enrollment_serials',[]),true)) · not on enrollment list
                    @elseif($d->status!=='active') · offline
                    @else · check permissions and verified poll
                    @endif
                @endif
            </option>
            @endforeach
        </select>
        <label class="form-label mt-3" for="finger">Finger index on device</label>
        <select class="form-select" name="finger" id="finger" required>
            <option value="">Choose a finger slot</option>
            @foreach(range(0,9) as $finger)
            <option value="{{ $finger }}" @selected((string)old('finger')===(string)$finger)>FID {{ $finger }}</option>
            @endforeach
        </select>
        <label class="d-block my-3"><input type="checkbox" required name="confirm" value="1"> I verified this new ID, name and terminal. Create the employee in Att2000_V4 and ADMS. The employee is ready at the scanner.</label>
        <button class="btn btn-primary" name="action" value="start" @disabled(!$ready || $online->isEmpty())>Start Enrollment</button>
        <p class="small mt-2 mb-0">Existing IDs are blocked. The scanner is instructed to leave existing fingerprints intact.</p>
    </form>
</div>
</section>
<section class="col-lg-7" id="enrollment-progress" aria-live="polite">
<div class="card p-3">
    <h5>Live enrollment status</h5>
    @if($job)
    <div class="my-2"><strong>{{ $job->badge }} · {{ $job->employee_name }}</strong><br>
        {{ $devices->get($job->device_id)?->name }} · {{ $job->serial }} · FID {{ $job->finger }}
    </div>
    <div class="alert {{ $state==='received'?'alert-success':($active?'alert-info':'alert-warning') }}">
        {{ $labels[$state] ?? $state }}
        @if($state==='failed') · Return {{ $job->ack_code }} @endif
        @if($active)<div data-poll class="small">Checks every 5 seconds. Requests expire after 15 minutes. Do not start another capture.</div>@endif
    </div>
    @if($active || $state==='setup')
        <form method="post" action="{{ route('admin.biometrics.enrollment') }}"{!! $state==='setup' ? ' class="mb-3"' : '' !!}>
            @csrf
            <input type="hidden" name="job" value="{{ $job->id }}"><input type="hidden" name="confirm" value="1">
            <button class="btn btn-outline-secondary btn-sm" name="action" value="cancel">Cancel this request</button>
        </form>
    @endif
    @if($state==='setup')
        <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
            @csrf
            <input type="hidden" name="job" value="{{ $job->id }}">
            <label class="d-block mb-2"><input type="checkbox" name="confirm" value="1" required> I checked both directories. Any existing attendance entry belongs to this employee and matches the ID and name above.</label>
            <button class="btn btn-outline-primary" name="action" value="resume">Resume registration</button>
        </form>
    @endif
    @if($restore)
    @php($steps=['new'=>'Waiting for the terminal','again'=>'Waiting for the terminal','ros'=>'Reading the user list','proved'=>'The employee is not on the terminal','pre'=>'Checking the empty finger slot','clear'=>'The slot is empty','usr'=>'Adding the employee','made'=>'Employee added','fp'=>'Sending the fingerprint','verify'=>'Sent · reading it back','rb'=>'Sent · reading it back'])
    <hr>
    <h5>Send this fingerprint back to the terminal</h5>
    @if($restore['state'])
    <div role="status" class="alert {{ $restore['open']?'alert-info':(in_array($restore['state'],['done','already_present'],true)?'alert-success':'alert-warning') }}">
        @if($restore['open'])
            {{ $steps[$restore['phase']] ?? $restore['phase'] }}
            @if($restore['punch'])<div class="fw-bold mt-1">Put a finger this terminal already knows on the scanner now. It reports its user count only after a punch.</div>@endif
            <div data-poll class="small">Checks every 5 seconds. This takes a few minutes.</div>
        @elseif($restore['state']==='done') Written and read back: the terminal holds exactly the stored fingerprint. Now punch with that finger.
        @elseif($restore['state']==='already_present') The terminal already has this fingerprint. Nothing was sent.
        @else Not completed · {{ $restore['state'] }} · {{ $restore['phase'] }}{{ $restore['note'] ? ' · '.$restore['note'] : '' }}
        @endif
    </div>
    @endif
    @if(!$restore['open'])
    <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
        @csrf
        <input type="hidden" name="job" value="{{ $job->id }}">
        <label class="d-block mb-2"><input type="checkbox" name="confirm" value="1" required> {{ $job->badge }} was deleted from {{ $devices->get($job->device_id)?->name }}, and I am standing at it.</label>
        <button class="btn btn-primary" name="action" value="restore">Send it back</button>
        <p class="small mt-2 mb-0">Adds only this employee and this finger. If the number or the slot is in use, nothing is sent.</p>
    </form>
    @endif
    @endif
    <hr>
    <h5>Branch distribution</h5>
    @if($progress)
        @php($left=count(array_filter($progress,fn($b)=>$b['open'])))
        <p class="mb-2"><strong>{{ count(array_filter($progress,fn($b)=>$b['ok'])) }} / {{ count($progress) }} branches have this finger</strong></p>
        @if($left)<div data-poll class="small mb-2">{{ $left }} still in progress. Checks every 5 seconds; you can leave this page. Nobody has to punch.</div>@endif
        <ul class="list-unstyled mb-3">
            @foreach($progress as $b)
            <li class="py-1 border-bottom d-flex justify-content-between gap-3"><span>{{ $devices->get($b['device'])?->name }}</span><span class="{{ $b['ok']?'text-success':($b['open']?'':'text-danger') }} text-end">{{ $b['text'] }}</span></li>
            @endforeach
        </ul>
        @if(array_filter($progress,fn($b)=>$b['retry']))
        <form method="post" action="{{ route('admin.biometrics.enrollment') }}" class="mb-3">
            @csrf
            <input type="hidden" name="job" value="{{ $job->id }}"><input type="hidden" name="confirm" value="1">
            <button class="btn btn-outline-primary btn-sm" name="action" value="retry_branches">Try the unfinished branches again</button>
        </form>
        @endif
    @endif
    @if($targets)
        <p>Send the employee record and finger {{ $job->finger }} to {{ count($targets) }} eligible branches. Existing employees and fingers on a terminal are never replaced.</p>
        <form method="post" action="{{ route('admin.biometrics.enrollment') }}">
            @csrf
            <input type="hidden" name="job" value="{{ $job->id }}">
            <input type="hidden" name="stamp" value="{{ $stamp }}">
            <label class="form-label" for="only">Send to</label>
            <select class="form-select mb-3" name="only" id="only" data-keep>
                <option value="">All {{ count($targets) }} branches</option>
                @foreach($targets as $id=>$serial)<option value="{{ $id }}">Only {{ $devices->get($id)->name }} · {{ $serial }}</option>@endforeach
            </select>
            <label class="d-block mb-3"><input type="checkbox" required name="confirm" value="1" data-keep> I checked the employee, the finger and where it goes.</label>
            <button class="btn btn-success" name="action" value="approve">Send to branches</button>
        </form>
    @elseif($state==='received' && !$progress)
        <p>{{ $plain ? 'Saved on the server and on this terminal only. No other branch can receive it at the moment.' : 'No additional eligible destinations. Check delivery status, terminal verification and identity conflicts. Refresh when more devices connect.' }}</p>
    @elseif($state!=='received')
        <p>Approval becomes available after a successful device reply and a matching fingerprint upload.</p>
    @endif
    @else
        <p>Choose a branch and start enrollment to follow the employee record, scanner prompt and fingerprint upload here.</p>
    @endif
</div>
<div class="card p-3 mt-3">
<h5>Recent requests</h5>
@forelse($recent as $item)
    <a class="py-2 border-bottom" href="{{ route('admin.biometrics.enrollment',['job'=>$item->id]) }}">
        #{{ $item->id }} · {{ $item->badge }} · {{ $item->employee_name }} · FID {{ $item->finger }} · {{ $devices->get($item->device_id)?->name }}
    </a>
@empty
    <small>No requests yet.</small>
@endforelse
</div>
</section>
</div>
@endsection
@section('extra_js')
@if($trial && (in_array($trial['state'],['sent','waiting'],true) || ($trial['state']==='reply' && !$trial['upload'] && time()<$trial['sent']+240)))
<script>
(() => {
  async function refreshTest() {
    const panel=document.getElementById('office-test');
    if (!panel) return;
    try {
      const res=await fetch(location.href,{cache:'no-store'});
      if (!res.ok || res.redirected) return;
      const next=new DOMParser().parseFromString(await res.text(),'text/html').getElementById('office-test');
      if (!next) return;
      panel.replaceWith(next);
      if (/WAITING|SENT|REPLY/.test(next.querySelector('[role="status"]')?.innerText || '') && Date.now()-start<245000)
        setTimeout(refreshTest,5000);
    } catch { panel.prepend('Refresh to check test status.'); }
  }
  const start=Date.now();
  setTimeout(refreshTest,5000);
})();
</script>
@endif
@if($active || ($restore['open'] ?? false) || array_filter($progress,fn($b)=>$b['open']))
<script>
(() => {
    const url = "?job={{ (int)$job->id }}";
    async function update() {
        const panel = document.getElementById('enrollment-progress');
        try {
            const response = await fetch(url, {cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'}});
            if (!response.ok || response.redirected) throw Error();
            const doc = new DOMParser().parseFromString(await response.text(),'text/html');
            const next = doc.getElementById('enrollment-progress');
            if (!next) throw Error();
            // A choice made while the status refreshes must not jump back.
            panel.querySelectorAll('[data-keep]').forEach((old, i) => {
                const now = next.querySelectorAll('[data-keep]')[i];
                if (now && now.name === old.name) old.type === 'checkbox' ? now.checked = old.checked : now.value = old.value;
            });
            panel.replaceWith(next);
            if (next.querySelector('[data-poll]')) setTimeout(update,5000);
        } catch {
            panel.prepend('Live update paused. Refresh to reconnect.');
        }
    }
    setTimeout(update,5000);
})();
</script>
@endif
@endsection
