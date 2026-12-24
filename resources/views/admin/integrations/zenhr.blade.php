@extends('admin.layout')

@section('title', 'ZenHR Delivery')
@section('page_title', 'ZenHR Delivery')
@section('page_subtitle', 'Punches on their way to ZenHR, and everything that needs a person.')

@section('content')
@if ($delivery)
    @php
        $states = ['running' => ['Running', 'good', 'bi-check-circle-fill'], 'waiting' => ['Waiting', 'warn', 'bi-hourglass-split'], 'stopped' => ['Stopped', 'bad', 'bi-x-circle-fill'], 'off' => ['Off', 'warn', 'bi-pause-circle-fill']];
        [$word, $tone, $icon] = $states[$delivery['state']];
        $dubai = fn ($t) => $t ? $t->setTimezone('Asia/Dubai')->format($t->setTimezone('Asia/Dubai')->isToday() ? 'H:i' : 'd M H:i') : '—';
        $unmatched = $delivery['unmatched'];
    @endphp
    <div class="dash-tiles">
        <div class="dash-tile">
            <span class="dash-label">Delivery</span>
            <span class="dash-figure dash-word">{{ $word }}</span>
            <span class="dash-note"><i class="bi {{ $icon }} dash-{{ $tone }}" aria-hidden="true"></i>
                @switch($delivery['state'])
                    @case('running') Last sign of life {{ $dubai($delivery['worker_at']) }} @break
                    @case('waiting') {{ $delivery['why'] }}. Next try in about {{ max(1, (int) ceil($delivery['wait'] / 60)) }} min @break
                    @case('stopped') No sign of life since {{ $dubai($delivery['worker_at']) }} @break
                    @default Switched off in the settings
                @endswitch
            </span>
        </div>
        <div class="dash-tile">
            <span class="dash-label">Accepted today</span>
            <span class="dash-figure">{{ number_format($delivery['accepted_today']) }}</span>
            <span class="dash-note">Last {{ $dubai($delivery['last_accepted']) }} · {{ number_format($delivery['accepted']) }} in total</span>
        </div>
        <div class="dash-tile">
            <span class="dash-label">Ready to go out</span>
            <span class="dash-figure">{{ number_format($delivery['queue']) }}</span>
            <span class="dash-note">Up to 15 every 30 seconds</span>
        </div>
        <div class="dash-tile">
            <span class="dash-label">Held back</span>
            <span class="dash-figure">{{ number_format(array_sum(array_column($unmatched, 'punches')) + $delivery['refused'] + $delivery['uncertain'] + $otherTypes->sum('punches')) }}</span>
            <span class="dash-note">Nobody else's punches wait for these</span>
        </div>
    </div>

    <section class="card dash-card" id="attention">
        <h2 class="dash-heading">Employee numbers missing in ZenHR</h2>
        @if ($unmatched)
            <p class="dash-empty mb-3">Add the number in ZenHR as the employee's employment number. The waiting punches then go out by themselves.</p>
            <div class="table-responsive">
                <table class="dash-table">
                    <thead><tr><th>Number</th><th>Name on the terminals</th><th class="dash-num">Waiting</th><th>First</th><th>Last</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($unmatched as $u)
                        <tr>
                            <th scope="row">{{ $u['badge'] }}</th>
                            <td>{{ $u['name'] ?: 'Not in the directory' }}@if ($u['why'] === 'ambiguous') <span class="dash-bad">· used twice in ZenHR</span>@endif</td>
                            <td class="dash-num">{{ number_format($u['punches']) }}</td>
                            <td>{{ $u['first'] }}</td>
                            <td>{{ $u['last'] }}</td>
                            <td class="dash-num">
                                <form method="POST" action="{{ route('admin.zenhr.decide') }}" class="dash-inline">
                                    @csrf
                                    <input type="hidden" name="badge" value="{{ $u['badge'] }}">
                                    <label><input type="checkbox" name="confirm" value="1" required> Sure</label>
                                    <button class="btn btn-sm btn-outline-secondary" name="action" value="hold" title="Keeps these punches here and stops waiting to send them">Do not send</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="dash-empty"><i class="bi bi-check-circle dash-good" aria-hidden="true"></i> Every number is known.</p>
        @endif
        @if ($otherTypes->isNotEmpty())
            <p class="dash-empty mt-3">{{ $otherTypes->map(fn ($t) => number_format($t->punches).' × '.$t->direction)->implode(', ') }}: ZenHR takes only check-in and check-out, so these stay here. They are in the list below.</p>
        @endif
    </section>

    <section class="card dash-card">
        <h2 class="dash-heading">Refused, unconfirmed and held punches</h2>
        @if ($problems)
            <p class="dash-empty mb-3">Unconfirmed punches are looked up in ZenHR after {{ \App\Services\ZenHrDeliveryRecovery::SETTLE_MINUTES }} minutes: found means done, not found means sent again. Refused punches are tried once a day.</p>
            <form method="POST" action="{{ route('admin.zenhr.decide') }}">
                @csrf
                <div class="table-responsive">
                    <table class="dash-table">
                        <thead><tr><th></th><th>Punch</th><th>Employee</th><th>Type</th><th>State</th><th>Reason</th><th>Next</th></tr></thead>
                        <tbody>
                        @foreach ($problems as $r)
                            <tr>
                                <td><input type="checkbox" name="keys[]" value="{{ $r->key }}" aria-label="Choose {{ $r->badge }} {{ $r->time }}"></td>
                                <th scope="row">{{ $r->time }}</th>
                                <td>{{ $r->badge }} {{ $r->name }}</td>
                                <td>{{ $r->direction }}</td>
                                <td>{{ ['failed' => 'Refused', 'unknown' => 'Unconfirmed', 'inflight' => 'Being sent', 'pending' => 'Queued again', 'needs_review' => 'Held'][$r->state] ?? $r->state }}</td>
                                <td class="dash-wrap">{{ $r->reason ?: '—' }}</td>
                                <td>{{ $r->next ? ($r->next->isPast() ? 'Next round' : 'After '.$dubai($r->next)) : ($r->state === 'needs_review' ? 'Waits for you' : ($r->state === 'failed' ? 'No more tries' : 'Next round')) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="dash-inline mt-3">
                    <label><input type="checkbox" name="confirm" value="1" required> Apply to the chosen punches</label>
                    <button class="btn btn-sm btn-primary" name="action" value="send">Send again now</button>
                    <button class="btn btn-sm btn-outline-secondary" name="action" value="recorded">Already in ZenHR</button>
                    <button class="btn btn-sm btn-outline-secondary" name="action" value="hold">Hold</button>
                    <button class="btn btn-sm btn-outline-secondary" name="action" value="release">Release held</button>
                </div>
            </form>
        @else
            <p class="dash-empty"><i class="bi bi-check-circle dash-good" aria-hidden="true"></i> None.</p>
        @endif
    </section>
@endif
<details class="card dash-card dash-fold" id="pending-attendance" @if ($pendingSearch !== '' || request()->has('pending_page')) open @endif>
    <summary><h2 class="dash-heading">All waiting punches</h2><span>{{ number_format((int) ($outboxStats['counts']['pending'] ?? 0)) }}</span><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
            <p class="small text-secondary">Every punch that has not left yet, oldest first, including those of people who are missing in ZenHR. Times are Dubai time.</p>
            <form method="GET" action="{{ route('admin.zenhr.index') }}#pending-attendance" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <div class="flex-grow-1">
                    <label for="pending-search" class="form-label small">Search badge, employee, device serial or alias</label>
                    <input id="pending-search" name="pending_search" type="search" class="form-control" maxlength="80" value="{{ $pendingSearch }}" placeholder="Employee or branch/device">
                </div>
                <button type="submit" class="btn btn-primary">Search</button>
                <a class="btn btn-outline-secondary" href="{{ route('admin.zenhr.index') }}#pending-attendance">Clear</a>
            </form>
            @unless ($directoryAvailable)
                <div class="alert alert-warning small">Legacy directory unavailable. Badge and device serial remain available; names and name search may be incomplete.</div>
            @endunless
            @if ($pendingSearchLimited)
                <div class="alert alert-info small">Name/alias search is limited to 500 matching directory IDs per type. Refine the search for complete results.</div>
            @endif
            @if ($pendingRows === null)
                <div class="alert alert-warning mb-0">Outbox storage is not provisioned.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead><tr><th>Badge</th><th>Employee</th><th>Branch / device alias</th><th>Device serial</th><th>Punch time (Dubai)</th><th>Direction</th><th>Source</th><th>Attempts</th><th>Status</th></tr></thead>
                        <tbody>
                            @forelse ($pendingRows as $row)
                                <tr>
                                    <td><code>{{ $row->badge_number }}</code></td>
                                    <td>{{ $row->employee_name ?: '—' }}</td>
                                    <td>{{ $row->device_alias ?: '—' }}</td>
                                    <td><code>{{ $row->device_serial ?: '—' }}</code></td>
                                    <td class="text-nowrap">{{ substr((string) $row->punched_at_local, 0, 19) }}</td>
                                    <td>{{ $row->direction ?: '—' }}</td>
                                    <td>{{ $row->source_kind }}</td>
                                    <td>{{ (int) $row->attempts }} @if ($row->last_error_code)<div class="small text-secondary">{{ $row->last_error_code }}</div>@endif</td>
                                    <td><span class="badge bg-warning text-dark">Pending</span></td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="text-center text-secondary py-4">No pending punches on this page.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $pendingRows->fragment('pending-attendance')->links('pagination::simple-bootstrap-5') }}
            @endif
</details>

<details class="card dash-card dash-fold" id="connection" @if (! $connection || $errors->any()) open @endif>
    <summary><h2 class="dash-heading">Connection and technical details</h2><span>{{ $connection ? 'Connected' : 'Not connected' }}</span><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
    <div class="row g-4">
    <div class="col-xl-8">
        <div class="card shadow-sm p-4">
            <div class="d-flex justify-content-between gap-2 align-items-center mb-3">
                <h5 class="mb-0"><i class="bi bi-cloud-check me-2"></i>ZenHR OAuth</h5>
                <span class="badge {{ $connection ? 'bg-success' : 'bg-secondary' }}">
                    {{ $connection ? 'Connected' : 'Not Connected' }}
                </span>
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <tbody>
                        <tr><th>Integration environment</th><td>AT2 · at2.superfix.ae</td></tr>
                        <tr><th>Application</th><td>Superfix ADMS Enterprise (separate from legacy Attendance API)</td></tr>
                        <tr><th>Callback URI</th><td><code>https://at2.superfix.ae/admin/integrations/zenhr/callback</code></td></tr>
                        <tr><th>OAuth credentials</th><td>{{ $credentialsReady ? 'Configured in AT2 environment' : 'Missing in AT2 environment' }}</td></tr>
                        <tr><th>Encrypted SQL storage</th><td>{{ $storageReady ? 'Available · adms.zenhr_connections' : 'DBA setup required · docs/sql/adms-zenhr-oauth-storage.sql' }}</td></tr>
                        <tr><th>Connected company ID</th><td>{{ $connection?->company_id ?? '—' }}</td></tr>
                        <tr><th>Token expiry (UTC)</th><td>{{ $connection?->token_expires_at ?? '—' }}</td></tr>
                        <tr><th>Last read-only verification (UTC)</th><td>{{ $connection?->last_verified_at ?? '—' }}</td></tr>
                        <tr><th>Attendance sync</th><td><strong>{{ $autoSendConfigured ? 'Automatic sending configured' : 'Automatic sending not configured' }}</strong></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-2">
                <form method="POST" action="{{ route('admin.zenhr.connect') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary"
                            @disabled(! $credentialsReady || ! $storageReady)>
                        <i class="bi bi-box-arrow-up-right me-1"></i> Connect ZenHR
                    </button>
                </form>
                <form method="POST" action="{{ route('admin.zenhr.test') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary" @disabled(! $connection)>
                        <i class="bi bi-shield-check me-1"></i> Test Connection (Read-Only)
                    </button>
                </form>
            </div>
            @unless ($credentialsReady && $storageReady)
                <div class="alert alert-warning mt-3 mb-0">
                    Complete AT2-only OAuth variables and have a SQL Server administrator provision the
                    dedicated <code>adms.zenhr_connections</code> table before authorizing.
                </div>
            @endunless
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card shadow-sm p-4">
            <h6>Approved OAuth scopes</h6>
            <div class="small text-secondary mb-3">The new AT2 application needs only these requested permissions.</div>
            <ul class="small ps-3 mb-3">
                <li><code>read:employee</code></li>
                <li><code>read:branch</code></li>
                <li><code>read:attendance_record</code></li>
                <li><code>create:attendance_detail</code></li>
                <li><code>bulk_insert:attendance_detail</code></li>
            </ul>
            <div class="alert alert-info small mb-0">
                Legacy AT1 API credentials are not used. Device ATTLOG reception, current SQL attendance,
                and hourly clock sync continue independently. No local employee mapping. Outbound delivery requires a verified ZenHR branch and POST body contract.
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card shadow-sm p-4">
            <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
                <h5 class="mb-0"><i class="bi bi-sliders me-2"></i>Technical details</h5>
                <span class="badge {{ $autoSendConfigured ? 'bg-success' : 'bg-secondary' }}">{{ $autoSendConfigured ? 'Auto-send configured · not a worker health check' : 'Auto-send not configured' }}</span>
            </div>
            <p class="text-secondary small mb-3">
                AT1 (HTTP) receives ZKTeco ATTLOG and answers commands; AT2 (HTTPS) collects from the authoritative
                <code>dbo.Attendance</code> ledger for sending. The outbox can also contain historical staged records.
                A pending row is not necessarily eligible for delivery.
            </p>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <tbody>
                        <tr><th>Source start (Dubai)</th><td>2026-11-12 00:00:00 onward</td></tr>
                        <tr><th>Outbox SQL</th><td>{{ $outboxStats['ready'] ? 'Ready · adms.zenhr_attendance_outbox' : 'Needs DBA setup · docs/sql/adms-zenhr-attendance-outbox.sql' }}</td></tr>
                        <tr><th>Automatic collection</th><td>{{ $autoCollect ? 'Configured on AT2 (after daemon restart)' : 'OFF · set ZENHR_OUTBOX_AUTO_COLLECT=true on AT2 after SQL setup' }}</td></tr>
                        <tr><th>Queued (not delivered)</th><td><strong>{{ number_format((int) ($outboxStats['counts']['pending'] ?? 0)) }}</strong></td></tr>
                        <tr><th>Needs review</th><td><strong>{{ number_format((int) ($outboxStats['counts']['needs_review'] ?? 0)) }}</strong> (including Hili clock repair period)</td></tr>
                        <tr><th>Accepted by ZenHR API</th><td>{{ number_format((int) ($outboxStats['counts']['sent'] ?? 0)) }}</td></tr>
                        <tr><th>Original SQL cursor</th><td>{{ $outboxStats['cursors']?->last_dbo_id ?? '—' }}</td></tr>
                        <tr><th>Staged ATTLOG cursor</th><td>{{ $outboxStats['cursors']?->last_adms_id ?? '—' }}</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="alert alert-warning mb-0 small">
                A connected OAuth account is not proof of attendance delivery.
                HTTP 202 indicates API acceptance, not confirmation of each punch in the ZenHR UI.
                This screen reports stored outbox states separately from the worker configuration.
            </div>
        </div>
    </div>
    </div>
</details>
@endsection

@section('extra_js')
<script>
(() => {
    const open = () => { const el = location.hash && document.getElementById(location.hash.slice(1)); if (el instanceof HTMLDetailsElement) el.open = true; };
    open();
    addEventListener('hashchange', open);
})();
</script>
@endsection
