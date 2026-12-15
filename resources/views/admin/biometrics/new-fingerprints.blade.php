@if(strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0)
@php($inbox = app(\App\Services\NewFingerprintInbox::class)->dashboard())
<section class="card mb-4" id="fingerprint-inbox">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0"><i class="bi bi-fingerprint me-2"></i>New fingerprints awaiting approval</h5>
            <a href="{{ route('admin.biometrics.review', ['tab'=>'sync']) }}">Delivery status</a>
        </div>
        @if(session('fingerprint_result'))
            <div class="alert alert-success">{{ session('fingerprint_result') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-warning">{{ $errors->first() }}</div>
        @endif
        @if(!$inbox)
            <div class="text-warning">Review unavailable. Check the fingerprint baseline and SQL connections.</div>
        @elseif($inbox['pending']->isEmpty())
            <p class="text-muted mb-0">No new fingerprints on this page.
                <a href="{{ route('admin.dashboard') }}">Refresh</a></p>
        @else
            @unless(config('zkteco.fingerprint_review_dispatch'))
                <div class="alert alert-warning">Delivery is disabled. Approvals will be queued.</div>
            @endunless
            <p class="small text-muted">Approve to queue all other registered devices. Offline devices wait for an authorized poll. Conflicts are held for review.</p>
            <div class="table-responsive"><table class="table align-middle">
                <thead><tr><th>Employee ID</th><th>Finger slot</th><th>Source</th><th>Last received</th><th>Decision</th></tr></thead>
                <tbody>
                @foreach($inbox['pending'] as $fp)
                    <tr>
                        <td>{{ $fp->employee_code }}</td><td>{{ $fp->template_index }}</td>
                        <td>{{ $inbox['targets']->get($fp->device_id)->name }} (#{{ $fp->device_id }})</td>
                        <td>{{ $fp->updated_at }}</td>
                        <td>
                            <form method="post" action="{{ route('admin.biometrics.inbox', $fp->id) }}">
                                @csrf
                                <input type="hidden" name="version" value="{{ $fp->version_hash }}">
                                <label class="d-block small"><input type="checkbox" name="create_user" value="1"> Send HR user record first</label>
                                <label class="d-block small mb-1"><input type="checkbox" name="confirm" value="1" required> Confirm decision for employee {{ $fp->employee_code }}</label>
                                <button class="btn btn-primary btn-sm" type="submit" name="action" value="approve">Approve &amp; sync to {{ $inbox['targets']->count()-1 }} devices</button>
                                <button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="reject">Reject</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        @if($inbox)
            {{ $inbox['pending']->fragment('fingerprint-inbox')->links() }}
        @endif
    </div>
</section>
@endif

@push('extra_js')
<script>
(() => {
    let busy = false;
    const idle = el => el && !el.contains(document.activeElement) &&
        !el.querySelector('input:checked');
    setInterval(async () => {
        const el = document.getElementById('fingerprint-inbox');
        if (busy || document.hidden || !idle(el)) return;
        busy = true;
        try {
            const response = await fetch(location.href, {
                headers: {'X-Fingerprint-Inbox':'1'}, cache:'no-store', redirect:'error'
            });
            if (!response.ok) return;
            const fresh = new DOMParser().parseFromString(await response.text(), 'text/html')
                .getElementById('fingerprint-inbox');
            if (fresh && idle(el)) el.replaceWith(fresh);
        } catch (_) {
            // Leave existing decisions intact on connection loss or session expiry.
        } finally {
            busy = false;
        }
    }, 30000);
})();
</script>
@endpush
