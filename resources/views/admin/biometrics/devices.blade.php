@extends('admin.layout')
@section('title','Device Management')
@section('page_title','Device Management')
@section('page_subtitle','Register branch terminals, review connections and control ADMS permissions.')
@section('content')
@php
    $url=route('admin.biometrics.devices');
    $labels=['attendance'=>'Receive attendance','fingerprints'=>'Receive fingerprints','preview'=>'Read fingerprint inventory','enrollment'=>'Remote enrollment','sync_out'=>'Receive approved sync commands'];
@endphp
<div class="row g-2 mb-3">
@foreach(['all'=>'All terminals','pending'=>'Pending approval','alerts'=>'Rapid IP changes · 24h','offline'=>'Offline or not admitted'] as $key=>$title)
<div class="col-6 col-xl-3">
<a class="card p-3 text-decoration-none {{ $key===$filter?'border-primary':'' }}" href="{{ $url }}?filter={{ $key }}">
    <span class="small">{{ $title }}</span><strong class="fs-4">{{ $stats[$key] }}</strong>
</a>
</div>
@endforeach
</div>
@if(!$ready)
<div class="alert alert-warning">Read-only view. Install database/sql/device_registry.sql in Att2000_V4 to enable registration, monitoring and permissions.</div>
@else
<details class="card p-3 mb-3" @if(old('action')==='register') open @endif>
    <summary class="fw-bold">+ Register a device by serial number</summary>
    <form class="row g-2 mt-1" method="post" action="{{ $url }}">
        @csrf
        <input type="hidden" name="revision" value="0">
        <label class="col-md-4">Serial number<input name="serial" value="{{ old('serial') }}" class="form-control" required maxlength="64" autocomplete="off"></label>
        <label class="col-md-4">Branch name<input name="branch" class="form-control" required maxlength="120" value="{{ old('branch') }}"></label>
        <label class="col-md-4">Model (optional)<input name="model" class="form-control" maxlength="60" value="{{ old('model') }}"></label>
        <label><input type="checkbox" name="confirm" value="1" required> I checked the serial on the terminal. Keep this device pending until approved.</label>
        <div><button class="btn btn-primary" name="action" value="register">Add to pending devices</button></div>
    </form>
</details>
@endif
@if($selected && $ready)
@php
    $sn=$selected['serial'];
    $rev=$selected['row']?->revision ?? 0;
    $status=$selected['state'];
@endphp
<section class="card p-3 mb-3">
<div class="d-flex justify-content-between">
    <h5>{{ $sn }} · {{ ucfirst($status) }}</h5><a href="{{ $url }}">Close details</a>
</div>
@if(!$selected['original'])
<div class="alert alert-info">ADMS reception only. The original attendance directory has no matching terminal. Approval here does not create a dbo.Device entry or enable device commands.</div>
@endif
<form method="post" action="{{ $url }}" class="row g-2">
    @csrf
    <input type="hidden" name="serial" value="{{ $sn }}">
    <input type="hidden" name="revision" value="{{ $rev }}">
    <label class="col-md-6">Branch name<input name="branch" class="form-control" maxlength="120" value="{{ $selected['branch'] }}" required></label>
    <label class="col-md-6">Model<input name="model" class="form-control" maxlength="60" value="{{ $selected['model'] }}"></label>
    <div class="d-flex gap-3 flex-wrap my-3">
    @foreach($labels as $key=>$title)
        <label><input type="checkbox" name="rights[]" value="{{ $key }}" @checked(in_array($key,$selected['rights'],true)) @disabled(!$selected['original'] && !in_array($key,['attendance','fingerprints'],true))> {{ $title }}</label>
    @endforeach
    </div>
    <p class="small">Permissions apply within server limits. Serial approval does not authenticate a device. Enrollment still requires a verified encrypted connection. Existing command restrictions remain in force.</p>
    <label><input type="checkbox" name="confirm" value="1" required> I checked this serial, branch and the selected permissions.</label>
    <div><button class="btn btn-primary" name="action" value="approve">{{ $status==='pending'?'Approve Device':($status==='approved'?'Save permissions':'Approve & activate') }}</button></div>
</form>
@if($status==='approved' || ($status==='pending' && $selected['row']))
<form class="mt-2" action="{{ $url }}" method="post" onsubmit="return confirm('This blocks device connections, including attendance uploads. Continue?')">
    @csrf
    <input type="hidden" name="serial" value="{{ $sn }}">
    <input type="hidden" name="revision" value="{{ $rev }}">
    <input type="hidden" name="confirm" value="1">
    <button class="btn btn-outline-danger" name="action" value="{{ $status==='approved'?'pause':'reject' }}">{{ $status==='approved'?'Pause device':'Reject Device' }}</button>
</form>
@endif
<hr>
<div class="row g-3">
<div class="col-xl-6">
<h6>Connection &amp; permission history · UTC</h6>
@forelse($events as $event)
<div class="py-2 border-bottom small">{{ $event->recorded_at }} · <strong>{{ $event->event_name }}</strong>
    @if($event->actor) · Admin #{{ $event->actor }} @endif
    <div>{{ $event->detail }}</div>
</div>
@empty
<p>No events yet.</p>
@endforelse
{{ $events->links() }}
</div>
<div class="col-xl-6">
<h6>Enrollment &amp; incoming sync requests · UTC</h6>
@forelse($commands as $cmd)
<div class="py-2 border-bottom small">{{ $cmd->updated_at }} · <strong>{{ $cmd->kind }} #{{ $cmd->id }}</strong> · {{ $cmd->state }}
<div>Employee {{ $cmd->badge }} · FID {{ $cmd->finger }} · Admin #{{ $cmd->actor }}</div></div>
@empty
<p>No requests yet.</p>
@endforelse
{{ $commands->links() }}
</div>
</div>
</section>
@endif
<div class="card p-3">
<form method="get" class="d-flex flex-wrap gap-2 mb-3">
    <input class="form-control w-auto flex-grow-1" name="q" value="{{ $q }}" placeholder="Branch, serial or model" maxlength="100">
    <select name="filter" class="form-select w-auto" aria-label="Status">
        @foreach(['all','pending','alerts','offline','inherited','approved','paused','rejected'] as $f)
        <option value="{{ $f }}" @selected($filter===$f)>{{ ucfirst($f) }}</option>
        @endforeach
    </select>
    <button class="btn btn-outline-primary">Filter</button>
    <a class="btn btn-light" href="{{ request()->fullUrl() }}">Refresh</a>
</form>
<p class="small">Inherited devices keep existing access. IP changes within two minutes are flagged for review. A shared proxy can hide the actual branch address. Counts reflect the latest terminal report. PUSH setup is sampled on options=all. Key presence alone does not verify the terminal.</p>
@if(!config('zkteco.auto_register_devices'))
<p class="small text-warning">Automatic discovery is off. Add new serials manually.</p>
@endif
<div class="table-responsive">
<table class="table align-middle table-sm">
<thead><tr><th>Branch / serial</th><th>Approval</th><th>Connection</th><th>Last observed IP</th><th>Users</th><th>Prints</th><th>PUSH setup</th><th>Last command poll</th><th>Enrollment</th><th></th></tr></thead>
<tbody>
@forelse($rows as $item)
@php
    $d=$item['d'];
    $r=$item['row'];
@endphp
<tr class="{{ $item['alert']?'table-warning':'' }}">
    <td><strong>{{ $item['branch'] ?: 'Unassigned' }}</strong><br>{{ $item['serial'] }}<br><small>{{ $item['model'] }}</small></td>
    <td>{{ ucfirst($item['state']) }}<br><small>{{ $item['original']?'Original roster':'ADMS only' }}</small></td>
    <td>{{ $item['online']?'Online':'—' }}<br><small>{{ $r?->last_contact ? gmdate('d M H:i',$r->last_contact).' UTC' : ($d?->last_seen?->diffForHumans() ?? 'No contact') }}</small></td>
    <td>{{ in_array($r?->last_ip,config('zkteco.registry_proxies',[]),true) ? 'Waiting for forwarded IP' : ($r?->last_ip ?? '—') }}
        @if($r?->previous_ip && !in_array($r->previous_ip,config('zkteco.registry_proxies',[]),true))<br><small>Previous {{ $r->previous_ip }}</small>@endif
        @if($item['alert'])<br><strong>Rapid IP change</strong>@endif
    </td>
    <td>{{ $item['info']['users'] ?? '—' }}</td><td>{{ $item['info']['prints'] ?? '—' }}</td>
    <td>{{ $item['push']['version'] }} · {{ $item['push']['key'] }}<br><small>{{ $item['push']['init_at'] }}</small></td>
    <td>{{ $item['push']['token'] }}<br><small>{{ $item['push']['transport'] }} · {{ $item['push']['poll_at'] }}</small></td>
    <td>{{ $d ? (['https'=>'Verified poll','http'=>'Ready · HTTP'][app(\App\Services\EmployeeEnrollment::class)->connection($d)] ?? 'Unavailable') : 'Unavailable' }}</td>
    <td><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.biometrics.devices',['serial'=>$item['serial']]) }}">{{ $item['state']==='pending'?'Review':'Manage' }}</a></td>
</tr>
@empty
<tr><td colspan="10">No devices match.</td></tr>
@endforelse
</tbody></table></div>
</div>
@endsection
