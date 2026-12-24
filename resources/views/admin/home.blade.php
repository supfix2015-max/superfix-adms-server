@extends('admin.layout')

@section('title', 'Dashboard')
@section('page_title', 'Dashboard')
@section('page_subtitle', 'Today across all branches, in Dubai time.')

@section('content')
    <div id="dashboard-live" class="dash">
        @include('admin.partials.dashboard-live')
    </div>
@endsection

@section('extra_js')
<script>
(() => {
    const box = document.getElementById('dashboard-live');
    let busy = false;
    const tip = () => box.querySelectorAll('[data-tip]').forEach(el => { el.title = el.dataset.tip; });
    tip();
    setInterval(async () => {
        if (busy || document.hidden || box.contains(document.activeElement)) return;
        busy = true;
        try {
            const r = await fetch(location.pathname, {headers: {'X-Dashboard': '1'}, cache: 'no-store', redirect: 'error'});
            if (r.ok) { box.innerHTML = await r.text(); tip(); }
        } catch (_) {
            // Keep the last numbers; their time stays visible.
        } finally {
            busy = false;
        }
    }, 60000);
})();
</script>
@endsection
