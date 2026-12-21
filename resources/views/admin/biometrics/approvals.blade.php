@extends('admin.layout')
@section('title','Fingerprint approvals')
@section('page_title','Approval center')
@section('page_subtitle','Review employee identities, then approve verified gaps for delivery.')
@section('content')
@if(session('approval_status'))
    <div class="alert alert-info">{{ session('approval_status') }}</div>
@endif
@if(config('zkteco.employee_registration_auto'))
    <div class="alert alert-warning">Automatic employee registration is enabled. Turn it off for manual review.</div>
@endif
<div class="row g-2 mb-3">
    @foreach([['Registration requests',$pending->count(),'#requests'],['Badges on hold',count($holds),'#holds'],['Confirmed terminals',$confirmed.' / '.count($devices),route('admin.biometrics.inventory')],['Ready slots',$ready,'#sync']] as [$title,$value,$link])
        <div class="col-6 col-xl-3"><a class="card p-3 text-decoration-none" href="{{ $link }}">
            <span class="small text-secondary">{{ $title }}</span><strong class="fs-4">{{ $value }}</strong>
        </a></div>
    @endforeach
</div>
<div class="d-flex flex-wrap gap-3 mb-3">
    <a href="{{ route('admin.dashboard') }}#fingerprint-inbox">New fingerprints</a>
    <a href="{{ route('admin.employees.device-registration') }}">Registration history</a>
    <a href="{{ route('admin.biometrics.report') }}">Saved comparison</a>
    <a href="{{ route('admin.biometrics.review',['tab'=>'sync']) }}">Delivery status</a>
</div>
<section class="card p-3 mb-3" id="requests">
    <h5>Employee registrations</h5>
    <p class="small text-muted">Check the badge and spelling with HR. Approval registers the employee in the attendance directory. Fingerprints require a separate decision. Rejecting a request holds this badge across branches.</p>
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Employee ID</th><th>Incoming name</th><th>Branch</th><th>Saved fingers</th><th>Review</th></tr></thead>
        <tbody>
        @forelse($pending as $r)
            <tr class="{{ $r->issue==='Name conflict' ? 'table-danger' : '' }}">
                <td>{{ $r->employee_code }}</td><td>{{ $r->incoming_name }}</td>
                <td>{{ $devices->get($r->device_id)?->name ?? 'Unknown' }}</td>
                <td>{{ implode(', ',$stats[$r->employee_code]['slots'] ?? []) === '' ? '—' : implode(', ',$stats[$r->employee_code]['slots'] ?? []) }}</td>
                <td>
                    <form method="post" action="{{ route('admin.biometrics.approvals') }}">
                        @csrf
                        <input type="hidden" name="registration" value="{{ $r->id }}">
                        <input type="hidden" name="stamp" value="{{ $r->stamp }}">
                        @if($r->issue)
                            <div class="text-danger fw-bold">{{ $r->issue }}</div>
                        @endif
                        <label class="small d-block mb-2"><input required type="checkbox" name="confirm" value="1"> I reviewed this badge and name.</label>
                        @if(!$r->issue)
                            <button class="btn btn-sm btn-success" name="action" value="approve">Approve registration</button>
                        @endif
                        <button class="btn btn-sm btn-outline-danger" name="action" value="reject" onclick="return confirm('Reject this request and block badge delivery?')">Reject &amp; hold</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5">No pending requests.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>
<section class="card p-3 mb-3" id="holds">
    <h5>Identity and template holds</h5>
    <p class="small text-muted">Saved comparison with current directory checks. Red rows indicate mismatched names. Template conflicts hold only the listed fingers.</p>
    @if(!$report)
        <p>No saved comparison has been imported.</p>
    @endif
    <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Employee ID</th><th>Names</th><th>Identity</th><th>Conflicting fingers</th><th>Potential gaps on badge</th></tr></thead>
        <tbody>
        @forelse($holds as $code=>$row)
            <tr class="{{ $row['conflict'] ? 'table-danger' : (!empty($stats[$code]['conflicts']) ? 'table-warning' : '') }}">
                <td><a href="{{ route('admin.biometrics.report',['q'=>$code]) }}">{{ $code }}</a></td>
                <td>{{ implode(' / ',$row['names']) ?: '—' }}</td><td>{{ $row['reason'] ?: 'Matched' }}</td>
                <td>{{ implode(', ',$stats[$code]['conflicts'] ?? []) === '' ? '—' : implode(', ',$stats[$code]['conflicts'] ?? []) }}</td>
                <td>{{ $stats[$code]['gaps'] ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">No holds in the saved comparison.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>
<section class="card p-3 mb-3" id="sync">
    <h5>Approve missing fingerprints</h5>
    @if(!config('zkteco.fingerprint_review_dispatch'))
        <div class="alert alert-warning">Device dispatch disabled. Decisions will remain queued.</div>
    @endif
    @if(!$confirmed)
        <div class="alert alert-warning">No confirmed terminal inventories. Serial previews cannot authorize device writes.
            <a href="{{ route('admin.biometrics.inventory') }}">Collect and verify terminal counts</a> using tokens or verified IP bindings.</div>
    @endif
    <form method="get" action="{{ route('admin.biometrics.approvals') }}#sync" class="row g-2 mb-3">
        <div class="col-md-5"><input class="form-control" name="q" value="{{ $q }}" placeholder="Employee ID or name" aria-label="Employee ID or name"></div>
        <div class="col-md-5"><select name="to" class="form-select" aria-label="Destination">
            <option value="">All eligible destinations</option>
            @foreach($devices as $d)
                <option value="{{ $d->id }}" @selected($to==$d->id)>{{ $d->name }}</option>
            @endforeach
        </select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary">Filter</button></div>
    </form>
    @if($batch)
        <form method="post" action="{{ request()->fullUrl() }}">
            @csrf
            <input type="hidden" name="stamp" value="{{ $stamp }}">
            <div class="table-responsive"><table class="table table-sm align-middle">
                <thead><tr><th><input type="checkbox" aria-label="Select this page" onchange="this.form.querySelectorAll('.slot-check').forEach(el=>el.checked=this.checked)"></th>
                    <th>Employee ID</th><th>Name</th><th>Finger</th><th>Destination branches</th></tr></thead>
                <tbody>
                @foreach($batch as $key=>$entry)
                    <tr><td><input class="slot-check" type="checkbox" name="slots[]" value="{{ $key }}" aria-label="{{ $key }}"></td>
                        <td>{{ $entry[2] }}</td><td>{{ $entry[4] }}</td><td>{{ explode(':',$key)[1] }}</td>
                        <td>{{ implode(', ',array_map(fn($id)=>$devices[$id]->name,$entry[3])) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            <label class="d-block mb-2"><input type="checkbox" name="confirm" value="1" required> I checked the selected fingers and destinations. Queue missing copies only.</label>
            <button class="btn btn-primary" name="action" value="sync">Queue selected slots</button>
        </form>
    @else
        <p>No eligible copies for the current filters.</p>
    @endif
    <div class="d-flex gap-3 my-2">
        @if($page>1)
            <a href="{{ request()->fullUrlWithQuery(['page'=>$page-1]) }}#sync">Previous</a>
        @endif
        @if($page*20<$ready)
            <a href="{{ request()->fullUrlWithQuery(['page'=>$page+1]) }}#sync">Next</a>
        @endif
    </div>
    <div class="small text-secondary">Delivery history across all branches</div>
    <div class="d-flex flex-wrap gap-3">
        @foreach($queue as $state=>$count)
            <span>{{ ucfirst(str_replace('_',' ',$state)) }} <strong>{{ $count }}</strong></span>
        @endforeach
    </div>
</section>
@endsection
