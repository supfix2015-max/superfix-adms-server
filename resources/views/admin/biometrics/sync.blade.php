@extends('admin.layout')
@section('title','Sync All Devices')
@section('page_title','Sync all devices')
@section('page_subtitle','See which fingerprints each device is missing, then send them.')
@section('content')
@php
    $url = route('admin.biometrics.sync');
    $reading = collect($devices)->contains(fn($d)=>$d['scan'] && (!$d['scan']['sent'] || \App\Services\FingerprintScan::windowOpen($d['scan'])));
    $unsaved = collect($devices)->sum('unsaved');
    $queued = collect($offers)->sum('queued');
    $link = fn($more) => $url.'?'.http_build_query(array_filter($more+['tab'=>$tab==='missing'?null:$tab,'device'=>$device,'q'=>$q]));
@endphp
@if($run && $run['left'])
<form method="post" action="{{ $url }}" class="alert alert-info d-flex flex-wrap gap-3 align-items-center" id="sync-continue" role="status">
    @csrf
    <input type="hidden" name="run" value="{{ $token }}"><input type="hidden" name="view" value="{{ $device }}">
    <span>Recording approvals: {{ $run['total']-$run['left'] }} of {{ $run['total'] }} fingers. Keep this page open.</span>
    <button class="btn btn-sm btn-primary" name="action" value="continue">Continue</button>
</form>
@endif

<section class="card p-3 mb-3">
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <form method="post" action="{{ $url }}" onsubmit="return confirm('Read all fingerprints from every device now? Do not enroll anybody on them until this is finished.')">
            @csrf
            <button class="btn btn-outline-primary" name="action" value="collect"><i class="bi bi-download"></i> 1. Read all devices</button>
        </form>
        <form method="post" action="{{ $url }}">
            @csrf
            <button class="btn btn-outline-primary" name="action" value="save" @disabled(!$unsaved)><i class="bi bi-database-add"></i> 2. Save {{ $unsaved ?: '' }} new in the database</button>
        </form>
        <form method="post" action="{{ $url }}" onsubmit="return confirm('Send {{ $all['copies'] }} missing fingerprint copies to all devices, without checking the names one by one?')">
            @csrf
            <input type="hidden" name="stamp" value="{{ $all['stamp'] }}">
            <button class="btn btn-success" name="action" value="approve_all" @disabled(!$all['copies'])><i class="bi bi-check2-all"></i> 3. Approve all · {{ $all['copies'] }}</button>
        </form>
        <a class="ms-auto" href="{{ request()->fullUrl() }}">Refresh</a>
        <a href="{{ route('admin.biometrics.review',['tab'=>'sync']) }}">Delivery status</a>
    </div>
    <p class="small text-secondary mt-2 mb-0">Each device is asked again before anything is written to it. A finger, name or permission that is already there is never replaced. Devices receive one finger at a time, so a long list can take many hours; attendance continues meanwhile.</p>
</section>

<section class="card p-3 mb-3" id="sync-devices" @if($reading || $queued) data-live @endif>
    <h5>Devices</h5>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Device</th><th class="text-end">On it</th><th class="text-end">Missing</th><th class="text-end">Waiting</th><th class="text-end">Failed</th><th class="text-end">Held</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @forelse($devices as $id=>$d)
            @php($o=$offers[$id])
            <tr class="{{ $device===$id ? 'table-active' : '' }}">
                <td><strong>{{ $d['name'] }}</strong><br><small class="text-secondary">{{ $d['serial'] }}</small></td>
                <td class="text-end">{{ $o['present'] }}</td>
                <td class="text-end fw-bold">{{ $o['missing'] }}</td>
                <td class="text-end">{{ $o['queued'] }}</td>
                <td class="text-end {{ $o['failed'] ? 'text-danger' : '' }}">{{ $o['failed'] }}</td>
                <td class="text-end">{{ $o['conflict'] }}</td>
                <td class="small" style="min-width:14rem">
                    @if($d['blocker'])<div class="text-danger">{{ $d['blocker'] }}</div>@endif
                    @if($d['status']!=='active')<div>Offline. Continues when it connects.</div>@endif
                    @if($d['scan'])<div class="text-secondary">Read: {{ \App\Services\FingerprintScan::windowOpen($d['scan']) ? 'receiving, '.count($d['scan']['reported']).' so far' : (\App\Services\FingerprintScan::finished($d['scan']) ? 'finished, '.count($d['scan']['reported']).' received' : \App\Services\FingerprintScan::label($d['scan'])) }}</div>@endif
                </td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-secondary" href="{{ $url }}?device={{ $id }}#names">Names</a>
                    <form method="post" action="{{ $url }}" class="d-inline" onsubmit="return confirm(@js('Send '.$o['copies'].' missing fingerprint copies to '.$d['name'].'?'))">
                        @csrf
                        <input type="hidden" name="device" value="{{ $id }}"><input type="hidden" name="stamp" value="{{ $o['stamp'] }}">
                        <button class="btn btn-sm btn-success" name="action" value="approve_all" @disabled(!$o['copies'])>Send all · {{ $o['copies'] }}</button>
                    </form>
                    @if($o['queued'])
                    <form method="post" action="{{ $url }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="device" value="{{ $id }}">
                        <button class="btn btn-sm btn-outline-danger" name="action" value="stop">Stop</button>
                    </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8">No devices yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<section class="card p-3" id="names">
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link {{ $tab==='missing'?'active':'' }}" href="{{ $url }}#names">Missing, by name</a></li>
        <li class="nav-item"><a class="nav-link {{ $tab==='send'?'active':'' }}" href="{{ $url }}?tab=send#names">Send from the database</a></li>
        <li class="nav-item"><a class="nav-link {{ $tab==='held'?'active':'' }}" href="{{ $url }}?tab=held#names">On hold · {{ count($held) }}</a></li>
    </ul>

    @if($tab==='send')
    <p>Choose employees, then the devices. Only fingers that a device does not have are sent.</p>
    <form method="post" action="{{ $url }}">
        @csrf
        <div class="row g-3">
            <div class="col-lg-7">
                <input type="search" class="form-control mb-2" placeholder="Filter by name or employee ID" aria-label="Filter employees" data-filter="#send-people">
                <div class="border rounded p-2" style="max-height:26rem;overflow:auto" id="send-people">
                    @forelse($people as $code=>$p)
                    <label class="d-flex gap-2 py-1 border-bottom" data-text="{{ mb_strtolower($code.' '.$p['name']) }}">
                        <input type="checkbox" name="people[]" value="{{ $p['value'] }}" @disabled($p['reason']!=='')>
                        <span class="flex-grow-1">{{ $code }} · {{ $p['name'] ?: 'No name' }}</span>
                        <small class="{{ $p['reason'] ? 'text-danger' : 'text-secondary' }} text-end">{{ $p['reason'] ?: count($p['fingers']).(count($p['fingers'])===1?' finger':' fingers').' · complete on '.$p['complete'].' of '.count($devices).' devices' }}</small>
                    </label>
                    @empty
                    No fingerprints in the database yet.
                    @endforelse
                </div>
            </div>
            <div class="col-lg-5">
                <label class="d-block mb-2 fw-bold"><input type="checkbox" data-all="#send-devices"> All devices</label>
                <div class="border rounded p-2" style="max-height:26rem;overflow:auto" id="send-devices">
                    @foreach($devices as $id=>$d)
                    <label class="d-block py-1 border-bottom"><input type="checkbox" name="devices[]" value="{{ $id }}" @disabled($d['blocker'])> {{ $d['name'] }}
                        @if($d['blocker'])<small class="d-block text-danger">{{ $d['blocker'] }}</small>@endif</label>
                    @endforeach
                </div>
            </div>
        </div>
        <button class="btn btn-success mt-3" name="action" value="send">Send to the chosen devices</button>
    </form>

    @elseif($tab==='held')
    <p>These fingerprints are left out until somebody decides. <a href="{{ route('admin.biometrics.approvals') }}">Approval center</a></p>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Employee ID</th><th>Name</th><th>Reason</th></tr></thead><tbody>
        @forelse($held as $code=>$h)
        <tr><td>{{ $code }}</td><td>{{ $h['name'] ?: '—' }}</td><td>@foreach($h['reasons'] as $reason=>$fingers)<div>{{ $reason }} · finger {{ implode(', ',$fingers) }}</div>@endforeach</td></tr>
        @empty
        <tr><td colspan="3">Nothing is on hold.</td></tr>
        @endforelse
    </tbody></table></div>

    @else
    <form method="get" action="{{ $url }}#names" class="row g-2 mb-3">
        <div class="col-md-5"><input class="form-control" name="q" value="{{ $q }}" placeholder="Name or employee ID" aria-label="Name or employee ID"></div>
        <div class="col-md-5"><select class="form-select" name="device" aria-label="Device">
            <option value="">All devices</option>
            @foreach($devices as $id=>$d)<option value="{{ $id }}" @selected($device===$id)>{{ $d['name'] }}</option>@endforeach
        </select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100">Show</button></div>
    </form>
    @if($rows)
    <form method="post" action="{{ $url }}">
        @csrf
        <input type="hidden" name="view" value="{{ $device }}">
        <label class="d-block mb-2"><input type="checkbox" data-all="#missing-names"> Select everything on this page</label>
        <div class="table-responsive"><table class="table align-middle" id="missing-names">
            <thead><tr><th>Employee</th><th>Missing on</th></tr></thead><tbody>
            @foreach($rows as $code=>$row)
            <tr><td><strong>{{ $code }}</strong><br>{{ $row['name'] }}</td><td>
                @foreach($row['choices'] as $id=>$c)
                <label class="border rounded px-2 py-1 me-1 mb-1 d-inline-block {{ $c['notes'] ? 'border-warning' : '' }}">
                    <input type="checkbox" name="items[]" value="{{ $c['value'] }}"> {{ $devices[$id]['name'] }}
                    <small class="text-secondary">finger {{ implode(', ',$c['fingers']) }}</small>
                    @foreach($c['notes'] as $note)<small class="d-block text-danger">{{ $note }}</small>@endforeach
                </label>
                @endforeach
            </td></tr>
            @endforeach
            </tbody></table></div>
        <button class="btn btn-success" name="action" value="approve_some">Send selected</button>
    </form>
    <div class="d-flex gap-3 mt-3">
        @if($page>1)<a href="{{ $link(['page'=>$page-1]) }}#names">Previous</a>@endif
        <span>Page {{ $page }} of {{ $pages }} · {{ $total }} employees</span>
        @if($page<$pages)<a href="{{ $link(['page'=>$page+1]) }}#names">Next</a>@endif
    </div>
    @else
    <p class="mb-0">Nothing to send here. If a device has a note in the list above, resolve that first.</p>
    @endif
    @endif
</section>
@endsection
@section('extra_js')
<script>
(() => {
    const next = document.getElementById('sync-continue');
    if (next) setTimeout(() => next.requestSubmit(next.querySelector('button')), 300);
    document.querySelectorAll('[data-all]').forEach(box => box.addEventListener('change', () =>
        document.querySelectorAll(box.dataset.all + ' input[type=checkbox]:not(:disabled)').forEach(el => el.checked = box.checked)));
    document.querySelectorAll('[data-filter]').forEach(field => {
        field.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
        field.addEventListener('input', () => document.querySelectorAll(field.dataset.filter + ' [data-text]').forEach(el =>
            el.classList.toggle('d-none', !el.dataset.text.includes(field.value.trim().toLowerCase()))));
    });
    // Only the device list refreshes. Names that were ticked below stay ticked.
    async function live() {
        const panel = document.getElementById('sync-devices');
        if (!panel?.hasAttribute('data-live') || next) return;
        if (!document.hidden) try {
            const res = await fetch(location.href, {cache:'no-store'});
            const fresh = res.ok && !res.redirected && new DOMParser().parseFromString(await res.text(),'text/html').getElementById('sync-devices');
            if (fresh) panel.replaceWith(fresh);
        } catch {}
        setTimeout(live, 20000);
    }
    setTimeout(live, 20000);
})();
</script>
@endsection
