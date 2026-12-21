@extends('admin.layout')
@section('title','Saved fingerprint inventory')
@section('page_title','Saved branch comparison')
@section('page_subtitle','Read-only preliminary inventory. A gap means the slot was absent from this upload.')
@section('content')
<a href="{{ route('admin.biometrics.inventory') }}">Return to live inventory</a>
@if(!$report)
    <div class="alert alert-info mt-3">No saved comparison yet. Import the verified archive from the server.</div>
@else
    @php($c=$report['counts'])
    <div class="card p-3 my-3">
        <div class="d-flex gap-3 flex-wrap">
            <strong>Last upload {{ \Carbon\Carbon::createFromTimestamp($report['last'],'Asia/Dubai')->format('d M Y H:i') }} Dubai</strong>
            <span>{{ $c['terminals'] }} terminals</span><span>{{ $c['badges'] }} badges</span>
            <span>{{ $c['slots'] }} slots</span><span>{{ number_format($c['copies']) }} copies</span>
        </div>
        <div class="my-2">{{ number_format($c['potential_gaps']) }} potential gaps · {{ $c['conflict_gaps'] }} on disputed slots · {{ number_format($c['other_gaps']) }} other gaps</div>
        <div class="d-flex gap-3 flex-wrap">
            <a href="{{ route('admin.biometrics.report',['show'=>'versions']) }}">{{ $c['conflicts'] }} template conflicts</a>
            <a href="{{ route('admin.biometrics.report',['show'=>'names']) }}">{{ $nameConflicts }} badges with conflicting names</a>
            <span>{{ $unresolved }} badges requiring identity review (including name conflicts)</span>
        </div>
        <details class="mt-2" @if($comparison['different']) open @endif>
            <summary>Terminal counts · {{ $comparison['matched'] }} equal · {{ $comparison['different'] }} different · {{ $comparison['unknown'] }} unavailable</summary>
            <p class="small">Difference = last reported terminal count minus saved unique slots. Counts may be from different times. Equal totals do not verify individual fingerprints.
                <a href="{{ route('admin.biometrics.inventory',['checks'=>1]) }}">Recheck a branch</a></p>
            <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Branch</th><th>Algorithm</th><th>Users</th><th>Terminal prints</th><th>Saved slots</th><th>Difference</th><th>Potential gaps</th></tr></thead>
            <tbody>
            @foreach($report['branches'] as $id=>$d)
                @php($info=$comparison['rows'][$id])
                <tr class="{{ $info['delta'] ? 'table-warning' : '' }}"><td><a href="{{ route('admin.biometrics.report',['to'=>$id]) }}">{{ $d['name'] }}</a></td>
                    <td>{{ $info['algorithm'] ?? '—' }}</td><td>{{ $info['users'] ?? '—' }}</td>
                    <td>{{ $info['prints'] ?? '—' }}</td><td>{{ $d['received'] }}</td>
                    <td><strong>{{ $info['delta']===null ? '—' : sprintf('%+d',$info['delta']) }}</strong></td><td>{{ $c['slots']-$d['received'] }}</td></tr>
            @endforeach
            </tbody></table></div>
        </details>
    </div>
    <div class="card p-3">
        <form method="get" class="row g-2">
            <div class="col-md-3"><input class="form-control" name="q" placeholder="Employee ID or name" value="{{ request('q') }}"></div>
            @foreach(['from'=>'Reported at','to'=>'Not reported at'] as $field=>$label)
                <div class="col-md-3"><select class="form-select" name="{{ $field }}" aria-label="{{ $label }}">
                    <option value="">{{ $label }} …</option>
                    @foreach($report['branches'] as $id=>$branch)
                        <option value="{{ $id }}" @selected(request($field)==$id)>{{ $branch['name'] }}</option>
                    @endforeach
                </select></div>
            @endforeach
            <div class="col-md-2"><select class="form-select" name="show" aria-label="Status">
                @foreach(['all'=>'All slots','versions'=>'Template conflicts','names'=>'Name conflicts','held'=>'Review','gaps'=>'Potential gaps'] as $key=>$label)
                    <option value="{{ $key }}" @selected(request('show')===$key)>{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="col-md-1"><button class="btn btn-primary">Filter</button></div>
        </form>
        <p class="my-2 small">Names reflect current directory and device registration records. Red indicates a name conflict. Amber indicates different templates. V1 and V2 identify versions within a slot without ranking them.</p>
        <div class="d-flex gap-3 mb-2">
            <strong>{{ $total }} slots</strong>
            @if($page>1)
                <a href="{{ request()->fullUrlWithQuery(['page'=>$page-1]) }}">Previous</a>
            @endif
            @if($page*30<$total)
                <a href="{{ request()->fullUrlWithQuery(['page'=>$page+1]) }}">Next</a>
            @endif
        </div>
        <div class="table-responsive" style="max-height:65vh">
            <table class="table table-bordered table-sm text-nowrap">
                <thead class="sticky-top table-light"><tr><th>Employee ID / names</th><th>Finger</th><th>Review</th><th>Gaps</th>
                    @foreach($report['branches'] as $branch)
                        <th>{{ $branch['name'] }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                @forelse($rows as $r)
                    <tr class="{{ $r['identity']['conflict'] ? 'table-danger' : ($r['versions']>1 ? 'table-warning' : '') }}">
                        <td class="position-sticky start-0" style="background-color:var(--bs-table-bg,white)">
                            <strong>{{ $r['code'] }}</strong> · {{ $r['total'] }} slots
                            @foreach($r['identity']['names'] as $name)
                                <div class="small">{{ $name }}</div>
                            @endforeach
                        </td>
                        <td>{{ $r['slot'] }}</td><td>{{ implode(' / ',$r['flags']) ?: '—' }}</td><td>{{ $r['gaps'] }}</td>
                        @foreach($report['branches'] as $id=>$branch)
                            <td>{{ isset($r['copies'][$id]) ? ($r['versions']>1 ? 'V'.$r['copies'][$id] : 'Reported') : 'Gap' }}
                            @if($r['identity']['conflict'])
                                <div class="small">{{ implode(' / ',$r['identity']['devices'][$id] ?? []) }}</div>
                            @endif
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($report['branches'])+4 }}">No matching slots.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
