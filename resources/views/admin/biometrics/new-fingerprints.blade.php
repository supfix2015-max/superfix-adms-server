@if(strcasecmp(request()->getHost(), 'at2.superfix.ae') === 0)
@php $inbox = app(\App\Services\NewFingerprintInbox::class)->dashboard(); @endphp
<section class="card mb-4" id="fingerprint-inbox">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0"><i class="bi bi-fingerprint me-2"></i>New fingerprints awaiting approval</h5>
            <div><a class="me-3" href="{{ route('admin.employees.device-registration', ['state'=>'pending']) }}">Employee registrations</a>
            <a href="{{ route('admin.biometrics.review', ['tab'=>'sync']) }}">Delivery status</a></div>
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
                @php $nameWarnings = app(\App\Services\FingerprintInventory::class)->warnings($inbox['pending']); @endphp
            <tbody>
                @foreach($inbox['pending'] as $fp)
                    <tr class="{{ isset($nameWarnings[$fp->employee_code]) ? 'table-danger' : '' }}">
                        <td>@if(isset($nameWarnings[$fp->employee_code])) <div class="fw-bold text-danger">Name conflict</div> @endif 
                            <strong>{{ $fp->employee_code }}</strong>
                            @if($fp->directory_code !== (string)$fp->employee_code)
                                <div class="small text-primary">Linked to {{ $fp->directory_code }}</div>
                            @endif
                            <div class="small">{{ $fp->identity_valid ? $fp->directory_name : ($fp->identity_missing ? 'Unknown badge' : 'Verify identity') }}</div>
                        </td><td>{{ $fp->template_index }}</td>
                        <td>{{ $inbox['targets']->get($fp->device_id)->name }} (#{{ $fp->device_id }})</td>
                        <td>{{ $fp->updated_at }}</td>
                        <td>
                            @if($fp->identity_missing && $inbox['identityReady'])
                                <details class="mb-2">
                                    <summary class="btn btn-sm btn-outline-primary">Create employee</summary>
                                    <form method="post" class="mt-2" action="{{ route('admin.biometrics.identity',$fp->id) }}">
                                        @csrf
                                        <input type="hidden" name="version" value="{{ $fp->version_hash }}">
                                        <input type="hidden" name="mode" value="create">
                                        <input type="hidden" name="code" value="{{ $fp->employee_code }}">
                                        <label>Verified name for {{ $fp->employee_code }}
                                            <input name="name" class="form-control form-control-sm" maxlength="40" required placeholder="Name in Latin letters">
                                        </label>
                                        <button class="btn btn-sm btn-primary">Preview employee</button>
                                    </form>
                                </details>
                                <details class="mb-2">
                                    <summary class="btn btn-sm btn-outline-primary">Link employee</summary>
                                    <form method="post" class="mt-2" action="{{ route('admin.biometrics.identity',$fp->id) }}">
                                        @csrf
                                        <input type="hidden" name="version" value="{{ $fp->version_hash }}">
                                        <input type="hidden" name="mode" value="link">
                                        <label>Existing employee badge
                                            <input name="code" class="form-control form-control-sm" inputmode="numeric" pattern="[0-9]{1,32}" required>
                                        </label>
                                        <button class="btn btn-sm btn-primary">Verify employee</button>
                                    </form>
                                </details>
                            @elseif(!$fp->identity_valid)
                                <div class="small text-warning">{{ $inbox['identityReady'] ? 'Check badge and directory before syncing.' : 'Identity setup required.' }}</div>
                            @endif
                            <form method="post" action="{{ route('admin.biometrics.inbox', $fp->id) }}">
                                @csrf
                                <input type="hidden" name="version" value="{{ $fp->version_hash }}">
                                @if($fp->identity_valid)
                                <input type="hidden" name="expected_badge" value="{{ $fp->directory_code }}">
                                <label class="d-block small"><input type="checkbox" name="create_user" value="1"> Send HR user record first</label>
                                @endif
                                <label class="d-block small mb-1"><input type="checkbox" name="confirm" value="1" required> Confirm decision for badge {{ $fp->directory_code }}, slot {{ $fp->template_index }}</label>
                                @if($fp->identity_valid)
                                <button class="btn btn-primary btn-sm" type="submit" name="action" value="approve">Approve &amp; sync to {{ $inbox['targets']->count()-1 }} devices</button>
                                @endif
                                <button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="reject">Reject finger</button>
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
        !el.querySelector('input:checked, details[open]');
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
