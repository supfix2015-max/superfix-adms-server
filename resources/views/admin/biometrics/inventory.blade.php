@extends('admin.layout')
@section('title','Fingerprint Management')
@section('page_title','Branch fingerprint inventory')
@section('page_subtitle','Compare each Employee ID and finger slot across registered terminals.')
@section('content')
@if(session('fleet_status'))
<div class="alert alert-info">{{ session('fleet_status') }}</div>
@endif
@if(!config('adms_pilot.enabled') || !config('adms_pilot.allow_historical'))
<div class="alert alert-warning">Full registry reception is off. Check the ADMS admission settings and serial allowlist.</div>
@endif
@if(!config('zkteco.fingerprint_review_dispatch'))
<div class="alert alert-warning">Device polling for fingerprint commands is off.</div>
@endif
<div class="card p-3 mb-3">
    <div class="d-flex flex-wrap gap-3 align-items-center">
        <a href="{{ route('admin.biometrics.report') }}">Saved comparison</a>
        <strong>{{ count($devices) }} terminals</strong>
        <span>{{ collect($scans)->filter(fn($s)=>!empty($s['confirmed']))->count() }} counts confirmed</span>
        <a href="{{ route('admin.biometrics.review',['tab'=>'sync']) }}">Delivery status</a>
        <a href="{{ request()->fullUrl() }}">Refresh</a>
        <form method="post" class="ms-auto" action="{{ route('admin.biometrics.inventory') }}"
            onsubmit="return confirm('Request a new inventory from all registered devices? Previous scan confirmations will reset for restarted scans.')">
            @csrf
            <button class="btn btn-outline-primary" name="action" value="collect">Collect from all branches</button>
            @if(config('zkteco.fingerprint_review_serial_only'))
            <button class="btn btn-outline-secondary" name="action" value="preview">Collect with serial preview</button>
            @endif
        </form>
    </div>
    @if(config('zkteco.fingerprint_review_serial_only'))
    <p class="small mt-2">Serial preview requests a read from allowlisted terminals. Reported slots are temporary and cannot authorize delivery. New enrollments during capture may be staged too. Avoid enrolling during capture and recheck afterward.</p>
    @endif
    <details class="mt-3" @if(!$total || session("fleet_status") || request("checks")) open @endif>
        <summary>Check device responses and confirm counts</summary>
        <p class="small mt-2">INFO is the last reported device count. The difference can change during capture. Repeats count identical uploads for the same employee and finger in this preview. Enter the total enrolled fingers shown on each terminal after uploads stop. A command acknowledgment alone does not verify completeness. Scans expire after 24 hours.</p>
        <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Branch / serial</th><th>Connection</th><th>Scan</th><th>Received slots</th><th>INFO prints</th><th>Difference</th><th>Repeats</th><th>Terminal count</th><th>Read one branch</th></tr></thead>
        <tbody>
        @foreach($devices as $d)
            @php($s=$scans[$d->id])
            @php($info=$comparison['rows'][$d->id])
            <tr><td>{{ $d->name }} <small>{{ $d->serial_number }}</small></td><td>{{ $d->status }}</td>
            <td>{{ \App\Services\FingerprintScan::label($s) }}</td>
            <td>{{ count($s['reported'] ?? []) + count($s['seen'] ?? []) }}</td>
            <td>{{ $info['prints'] ?? '—' }}</td>
            <td class="{{ $info['delta'] ? 'table-warning' : '' }}">{{ $info['delta']===null ? '—' : sprintf('%+d',$info['delta']) }}</td>
            <td>{{ \App\Services\FingerprintScan::preliminary($s) ? ($s['repeats'] ?? '—') : '—' }}</td>
            <td>
            @if(\App\Services\FingerprintScan::preliminary($s))
                {{ \App\Services\FingerprintScan::windowOpen($s) ? 'Capturing · no sync' : 'Preview only' }}
            @elseif(!empty($s['confirmed']))
                Verified
            @elseif(\App\Services\FingerprintScan::confirmable($s,count($s['seen'] ?? [])))
                <form method="post" class="d-flex gap-2" action="{{ route('admin.biometrics.inventory') }}">
                    @csrf
                    <input type="hidden" name="device" value="{{ $d->id }}">
                    <input type="hidden" name="wire" value="{{ $s['wire'] }}">
                    <input aria-label="Enrolled fingers on {{ $d->name }}" type="number" min="0" name="count" style="width:7rem" required>
                    <button class="btn btn-sm btn-outline-success" name="action" value="confirm">Verify</button>
                </form>
            @else
                Waiting
            @endif
            </td><td>
                @if($canPreview($d))
                <form method="post" action="{{ route('admin.biometrics.inventory') }}" onsubmit="return confirm('Replace this branch’s temporary preview? Avoid new enrollments during capture. The saved comparison stays unchanged.')">
                    @csrf
                    <input type="hidden" name="device" value="{{ $d->id }}">
                    <button class="btn btn-sm btn-outline-secondary" name="action" value="preview_one">Recheck branch</button>
                </form>
                @endif
            </td></tr>
        @endforeach
        </tbody></table></div>
    </details>
</div>
<div class="card p-3">
    <form method="get" class="row g-2 mb-3">
        <div class="col-md-3"><input name="q" class="form-control" value="{{ $query }}" placeholder="Employee ID or name" aria-label="Employee ID or name"></div>
        @foreach(['from'=>'Present at','to'=>'Missing at'] as $field=>$label)
            <div class="col-md-3"><select name="{{ $field }}" class="form-select" aria-label="{{ $label }}">
                <option value="">{{ $label }} …</option>
                @foreach($devices as $d)
                    <option value="{{ $d->id }}" @selected($$field==$d->id)>{{ $d->name }}</option>
                @endforeach
            </select></div>
        @endforeach
        <div class="col-md-2"><select class="form-select" name="show" aria-label="Filter">
            @foreach(['all'=>'All slots','reported'=>'Reported by serial','missing'=>'Missing','conflict'=>'Name conflicts','held'=>'Held','ready'=>'Ready to sync','unverified'=>'Unverified'] as $v=>$label)
                <option value="{{ $v }}" @selected($show===$v)>{{ $label }}</option>
            @endforeach
        </select></div>
        <div class="col-md-1"><button class="btn btn-primary">Filter</button></div>
    </form>
    <div class="d-flex gap-3 flex-wrap align-items-center">
        <strong>{{ $total }} matching slots</strong>
        @if($page>1)
            <a href="{{ request()->fullUrlWithQuery(['page'=>$page-1]) }}">Previous</a>
        @endif
        @if($page*25<$total)
            <a href="{{ request()->fullUrlWithQuery(['page'=>$page+1]) }}">Next</a>
        @endif
        @if($copies)
            <form class="ms-auto" method="post" action="{{ request()->fullUrl() }}" onsubmit="return confirm('Approve {{ $copies }} missing copies on this page?')">
                @csrf
                <input type="hidden" name="signature" value="{{ $signature }}">
                <button class="btn btn-primary" name="action" value="sync">Approve {{ $copies }} missing copies on this page</button>
            </form>
        @endif
    </div>
    <p class="small text-muted mt-2">Reported = preliminary serial response. Present = verified upload. Stored = older server record. Missing = verified gap. Unverified = incomplete scan. Delivery states such as done still need a fresh scan. Red rows have conflicting names.</p>
    <div class="table-responsive" style="max-height:65vh">
    <table class="table table-bordered table-sm align-middle text-nowrap">
        <thead class="sticky-top table-light"><tr><th>Employee ID / names</th><th>Finger</th><th>Review</th><th>Missing</th>
        @foreach($devices as $d)
            <th>{{ $d->name }}</th>
        @endforeach
        </tr></thead>
        <tbody>
        @forelse($rows as $key=>$r)
            <tr class="{{ $r['identity']['conflict'] ? 'table-danger' : '' }}">
                <td class="position-sticky start-0" style="background-color:{{ $r['identity']['conflict'] ? '#f8d7da' : 'white' }}">
                    <strong>{{ $r['code'] }}</strong> <small>· {{ $r['total'] }} slots</small>
                    @foreach($r['identity']['names'] as $name)
                        <div class="small">{{ $name }}</div>
                    @endforeach
                </td>
                <td>{{ $r['slot'] }}</td>
                <td>{{ $r['reason'] ?: (isset($plan[$key]) ? 'Ready' : '—') }}</td>
                <td>{{ count($r['missing']) }}</td>
                @foreach($r['cells'] as $id=>$cell)
                    <td class="{{ $cell==='Missing' ? 'text-danger fw-bold' : ($cell==='Present' ? 'text-success' : '') }}">
                        {{ $cell }}
                        @if($r['identity']['conflict'])
                            <div class="small">{{ implode(' / ',$r['identity']['devices'][$id] ?? []) }}</div>
                        @endif
                    </td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($devices)+4 }}">No matching fingerprints.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>
@endsection
