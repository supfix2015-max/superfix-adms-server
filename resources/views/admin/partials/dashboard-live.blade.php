@php
    $zone = 'Asia/Dubai';
    $branches = $d['branches'];
    $terminals = $branches ?? [];
    $online = array_filter($terminals, fn ($b) => $b['online']);
    $z = $d['zenhr'];
    $zState = ['running' => ['Running', 'good'], 'waiting' => ['Waiting', 'warn'], 'stopped' => ['Stopped', 'bad'], 'off' => ['Off', 'warn']][$z['state'] ?? ''] ?? ['Unavailable', 'warn'];
    $lastBranch = collect($branches ?? [])->filter(fn ($b) => $b['last'])->sortByDesc(fn ($b) => $b['last'])->first();
    $clock = fn ($t) => $t ? $t->format($t->isToday() ? 'H:i' : 'd M H:i') : '—';
@endphp

<div class="dash-tiles">
    <a class="dash-tile" href="{{ route('admin.device-connectivity.index') }}">
        <span class="dash-label">Terminals online</span>
        <span class="dash-figure">{{ $branches === null ? '—' : count($online) }}<small>{{ $branches === null ? '' : ' / '.count($terminals) }}</small></span>
        <span class="dash-note">
            @if ($branches === null) Not available right now
            @elseif (count($online) === count($terminals)) <i class="bi bi-check-circle-fill dash-good" aria-hidden="true"></i> All in contact
            @else <i class="bi bi-exclamation-triangle-fill dash-bad" aria-hidden="true"></i> {{ count($terminals) - count($online) }} offline
            @endif
        </span>
    </a>
    <a class="dash-tile" href="{{ route('admin.attendance.index') }}">
        <span class="dash-label">Punches today</span>
        <span class="dash-figure">{{ $d['today'] ? number_format($d['today']['punches']) : '—' }}</span>
        <span class="dash-note">
            @if ($d['today']) {{ number_format($d['today']['people']) }} {{ $d['today']['people'] === 1 ? 'person' : 'people' }}@if ($lastBranch), last {{ $clock($lastBranch['last']) }} at {{ $lastBranch['name'] }}@endif
            @else Not available right now @endif
        </span>
    </a>
    @if (config('zenhr.enabled', false))
        <a class="dash-tile" href="{{ route('admin.zenhr.index') }}">
            <span class="dash-label">ZenHR delivery</span>
            <span class="dash-figure dash-word">{{ $zState[0] }}</span>
            <span class="dash-note">
                <i class="bi {{ $zState[1] === 'good' ? 'bi-check-circle-fill dash-good' : ($zState[1] === 'bad' ? 'bi-x-circle-fill dash-bad' : 'bi-exclamation-triangle-fill dash-warn') }}" aria-hidden="true"></i>
                @if ($z) {{ number_format($z['accepted_today']) }} accepted today, last {{ $clock($z['last_accepted']?->setTimezone($zone)) }}
                @else Not available right now @endif
            </span>
        </a>
    @endif
    <a class="dash-tile" href="#attention">
        <span class="dash-label">Needs attention</span>
        <span class="dash-figure">{{ count($d['attention']) }}</span>
        <span class="dash-note">
            @if ($d['attention']) {{ $d['attention'][0]['title'] }}
            @else <i class="bi bi-check-circle-fill dash-good" aria-hidden="true"></i> Nothing open @endif
        </span>
    </a>
</div>

<div class="dash-columns">
    <section class="card dash-card" aria-labelledby="dash-shortcuts">
        <h2 id="dash-shortcuts" class="dash-heading">Shortcuts</h2>
        <div class="dash-shortcuts">
            @foreach (\App\Support\AdminMenu::shortcuts() as $s)
                <a class="dash-shortcut" href="{{ $s['route'] }}">
                    <i class="bi {{ $s['icon'] }}" aria-hidden="true"></i>
                    <span><strong>{{ $s['label'] }}</strong><small>{{ $s['text'] }}</small></span>
                </a>
            @endforeach
        </div>
    </section>

    <section class="card dash-card" id="attention" aria-labelledby="dash-attention">
        <h2 id="dash-attention" class="dash-heading">Needs attention</h2>
        @forelse ($d['attention'] as $a)
            <a class="dash-alert dash-{{ $a['level'] }}" href="{{ $a['route'] }}">
                <i class="bi {{ $a['icon'] }}" aria-hidden="true"></i>
                <span><strong>{{ $a['title'] }}</strong><small>{{ $a['text'] }}</small></span>
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
        @empty
            <p class="dash-empty"><i class="bi bi-check-circle dash-good" aria-hidden="true"></i> Everything is in order.</p>
        @endforelse
    </section>
</div>

<div class="dash-columns dash-wide">
    <section class="card dash-card" aria-labelledby="dash-branches">
        <h2 id="dash-branches" class="dash-heading">Branches today</h2>
        @if ($branches === null)
            <p class="dash-empty">Not available right now.</p>
        @else
            @php($most = max(1, ...array_column($branches, 'punches')))
            <div class="table-responsive">
                <table class="dash-table dash-table-branches">
                    <thead><tr><th>Branch</th><th>Terminal</th><th class="dash-num dash-people">People</th><th class="dash-num">Punches</th><th class="dash-barcell" aria-hidden="true"></th><th class="dash-num">Last punch</th></tr></thead>
                    <tbody>
                    @foreach ($branches as $b)
                        <tr>
                            <th scope="row">{{ $b['name'] }}</th>
                            <td>
                                @if ($b['online']) <span class="dash-state"><i class="dash-dot dash-dot-good" aria-hidden="true"></i>Online</span>
                                @else <span class="dash-state dash-bad"><i class="dash-dot dash-dot-bad" aria-hidden="true"></i>Offline since {{ $clock($b['seen']) }}</span> @endif
                            </td>
                            <td class="dash-num dash-people">{{ $b['people'] ?: '–' }}</td>
                            <td class="dash-num">{{ $b['punches'] ?: '–' }}</td>
                            <td class="dash-barcell" aria-hidden="true"><span class="dash-bar" style="width:{{ round($b['punches'] / $most * 100, 1) }}%"></span></td>
                            <td class="dash-num">{{ $b['office'] && ! $b['punches'] ? 'Enrollment only' : $clock($b['last']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="dash-stack">
        <section class="card dash-card" aria-labelledby="dash-week">
            <h2 id="dash-week" class="dash-heading">Punches, last 7 days</h2>
            @if ($d['trend'] === null)
                <p class="dash-empty">Not available right now.</p>
            @else
                @php($top = max(1, ...array_column($d['trend'], 'punches')))
                <ol class="dash-week">
                    @foreach ($d['trend'] as $t)
                        <li data-tip="{{ $t['day']->format('l d M') }}: {{ number_format($t['punches']) }} punches{{ $loop->last ? ' so far' : '' }}">
                            <b>{{ number_format($t['punches']) }}</b>
                            <span class="dash-col {{ $loop->last ? 'is-today' : '' }}" style="height:{{ $t['punches'] ? max(2, round($t['punches'] / $top * 100, 1)) : 0 }}%"></span>
                            <small>{{ $loop->last ? 'Today' : $t['day']->format('D') }}</small>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        <section class="card dash-card" aria-labelledby="dash-latest">
            <h2 id="dash-latest" class="dash-heading">Latest punches</h2>
            @forelse ($d['latest'] ?? [] as $p)
                <div class="dash-punch">
                    <span><strong>{{ $p['name'] ?? $p['badge'] }}</strong><small>{{ $p['name'] ? $p['badge'].' · ' : '' }}{{ $p['branch'] }}</small></span>
                    <span class="dash-num"><strong>{{ $clock($p['at']) }}</strong><small>{{ $p['status'] ?: '—' }}</small></span>
                </div>
            @empty
                <p class="dash-empty">{{ $d['latest'] === null ? 'Not available right now.' : 'No punches yet.' }}</p>
            @endforelse
        </section>
    </div>
</div>

<p class="dash-foot">Updated {{ $d['at']->format('H:i:s') }}. Refreshes every minute.</p>
