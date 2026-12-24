<!DOCTYPE html>
<html lang="en">
@php
    $pageTitle = trim($__env->yieldContent('page_title', 'Dashboard'));
    $pageSubtitle = trim($__env->yieldContent('page_subtitle', 'Device connectivity and attendance management.'));
    $originalMode = config('legacy_attendance.browser_enabled', false);

    $navGroups = \App\Support\AdminMenu::groups();
    $navCounts = \App\Services\OperationsDashboard::counts();
    $isActiveNavLeaf = $hasActiveNav = \App\Support\AdminMenu::active(...);
    $navCount = static fn (array $node): int => isset($node['children'])
        ? array_sum(array_map(static fn ($c) => $navCounts[$c['count'] ?? ''] ?? 0, $node['children']))
        : (int) ($navCounts[$node['count'] ?? ''] ?? 0);
@endphp
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'ADMS') - Admin Panel</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800|instrument-sans:400,500,600,700" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="/enterprise-ui.css?v={{ filemtime(public_path('enterprise-ui.css')) }}">
    @yield('extra_css')
    @stack('extra_css')
</head>
<body>
    <div class="admin-overlay" data-sidebar-close></div>

    <div class="admin-shell">
        <aside class="admin-sidebar" id="adminSidebar">
            <div class="sidebar-inner">
                <div class="sidebar-brand">
                    <div class="sidebar-brand-mark">
                        <i class="bi bi-fingerprint"></i>
                    </div>
                    <div class="sidebar-brand-text">
                        <strong>ADMS Enterprise</strong>
                        <span>Biometric control workspace</span>
                    </div>
                </div>

                <nav class="sidebar-nav sidebar-accordion" aria-label="ADMS Enterprise navigation">
                    @foreach ($navGroups as $group)
                        @php($groupActive = $hasActiveNav($group))
                        @php($groupCount = $navCount($group))
                        @if (! isset($group['children']))
                            <a href="{{ $group['route'] }}" class="sidebar-group-toggle sidebar-direct {{ $groupActive ? 'is-current is-page' : '' }}" @if($groupActive) aria-current="page" @endif>
                                <i class="bi {{ $group['icon'] }}" aria-hidden="true"></i>
                                <span>{{ $group['label'] }}</span>
                                @if ($groupCount)<b class="sidebar-count" title="{{ $groupCount }} to look at">{{ $groupCount > 99 ? '99+' : $groupCount }}</b>@endif
                            </a>
                            @continue
                        @endif
                        <details class="sidebar-group" data-nav-group="{{ $group['id'] }}" @if($groupActive) open @endif>
                            <summary class="sidebar-group-toggle {{ $groupActive ? 'is-current' : '' }}">
                                <i class="bi {{ $group['icon'] }}" aria-hidden="true"></i>
                                <span>{{ $group['label'] }}</span>
                                @if ($groupCount)<b class="sidebar-count" title="{{ $groupCount }} to look at">{{ $groupCount > 99 ? '99+' : $groupCount }}</b>@endif
                                <i class="bi bi-chevron-down sidebar-chevron" aria-hidden="true"></i>
                            </summary>
                            <div class="sidebar-group-contents">
                                @foreach ($group['children'] as $item)
                                    @if (! empty($item['children']))
                                        @php($subActive = $hasActiveNav($item))
                                        <details class="sidebar-subgroup" data-nav-subgroup="{{ $group['id'] }}-{{ $loop->index }}" @if($subActive) open @endif>
                                            <summary class="sidebar-subgroup-toggle {{ $subActive ? 'is-current' : '' }}">
                                                <i class="bi {{ $item['icon'] }}" aria-hidden="true"></i>
                                                <span>{{ $item['label'] }}</span>
                                                <i class="bi bi-chevron-down sidebar-chevron" aria-hidden="true"></i>
                                            </summary>
                                            <div class="sidebar-subgroup-contents">
                                                @foreach ($item['children'] as $action)
                                                    @include('admin.partials.menu-link', ['item' => $action])
                                                @endforeach
                                            </div>
                                        </details>
                                    @else
                                        @include('admin.partials.menu-link', ['item' => $item])
                                    @endif
                                @endforeach
                            </div>
                        </details>
                    @endforeach
                </nav>
            </div>
        </aside>

        <main class="admin-workspace">
            <div class="workspace-topbar">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open navigation">
                    <i class="bi bi-list"></i>
                </button>

                <div class="workspace-context">
                    <span class="workspace-context-pill">
                        <i class="bi bi-shield-check"></i>
                        Enterprise Access
                    </span>
                    <span class="workspace-context-pill">
                        <i class="bi bi-calendar3"></i>
                        {{ now()->format('d M Y') }}
                    </span>
                </div>

                <div class="workspace-context">
                    @auth
                        <span class="workspace-context-pill">
                            <i class="bi bi-person-circle"></i>
                            {{ auth()->user()->name }}
                        </span>
                    @endauth
                    <span class="workspace-context-pill">
                        <i class="bi bi-globe2"></i>
                        Open Access
                    </span>
                </div>
            </div>

            <header class="workspace-header">
                <div class="workspace-header-copy">
                    <span class="eyebrow">Admin Workspace</span>
                    <h1>{{ $pageTitle }}</h1>
                    <p>{{ $pageSubtitle }}</p>
                </div>

                <div class="workspace-header-meta">
                    @hasSection('page_actions')
                        <div class="toolbar-actions">
                            @yield('page_actions')
                        </div>
                    @endif

                    <div class="meta-stack">
                        <span class="meta-chip">
                            <i class="bi bi-broadcast-pin"></i>
                            ADMS Push
                        </span>
                        <span class="meta-chip">
                            <i class="bi {{ $originalMode ? 'bi-database' : 'bi-activity' }}"></i>
                            {{ $originalMode ? 'SQL Server Source' : 'Live Operations' }}
                        </span>
                    </div>
                </div>
            </header>

            @if (session('success'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    {{ session('success') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            @if (session('error'))
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    {{ session('error') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <strong class="d-block mb-1">Please review the highlighted issues.</strong>
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            <section class="content-stage">
                @yield('content')
            </section>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (() => {
            const body = document.body;
            const toggle = document.getElementById('sidebarToggle');
            const closeTargets = document.querySelectorAll('[data-sidebar-close]');

            if (!toggle) {
                return;
            }

            toggle.addEventListener('click', () => {
                body.classList.toggle('sidebar-open');
            });

            closeTargets.forEach((target) => {
                target.addEventListener('click', () => {
                    body.classList.remove('sidebar-open');
                });
            });

            window.addEventListener('resize', () => {
                if (window.innerWidth > 991) {
                    body.classList.remove('sidebar-open');
                }
            });

            // Nested native details provide keyboard + screenreader behavior.
            // Keep only ONE top-level section open; opening a nested section
            // closes its siblings. Active-route sections are open on page load.
            const sidebar = document.getElementById('adminSidebar');
            const rootGroups = [...sidebar.querySelectorAll('.sidebar-group')];
            rootGroups.forEach(group => group.addEventListener('toggle', () => {
                if (group.open) {
                    rootGroups.filter(other => other !== group).forEach(other => { other.open = false; });
                }
            }));
            sidebar.querySelectorAll('.sidebar-subgroup').forEach(section => {
                section.addEventListener('toggle', () => {
                    if (!section.open) return;
                    const others = section.parentElement.querySelectorAll('.sidebar-subgroup');
                    others.forEach(other => { if (other !== section) other.open = false; });
                });
            });
        })();
    </script>
    @yield('extra_js')
    @stack('extra_js')
</body>
</html>
