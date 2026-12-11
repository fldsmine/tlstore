<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="asset-version" content="{{ $assetVersion }}">
    <meta property="og:image" content="@yield('og_image', asset('images/tlstore.jpg'))">
    <link rel="icon" href="{{ versioned_asset('images/favicon.png') }}">
    <title>{{ $title ?? 'Admin' }} · TL Store</title>
    <style>
        :root{color-scheme:light;--ink:#132d23;--muted:#64756d;--green:#08734f;--green-dark:#07583e;--wash:#f1f5f2;--line:#dce6df;--white:#fff;--gold:#e5ae2e;--red:#b42318;--shadow:0 12px 35px rgba(19,45,35,.08)}*{box-sizing:border-box}body{margin:0;background:var(--wash);color:var(--ink);font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}button,input,select,textarea{font:inherit}a{color:inherit;text-decoration:none}.shell{min-height:100vh;display:grid;grid-template-columns:260px minmax(0,1fr)}.sidebar{background:#102f23;color:#e9f4ed;min-height:100vh;padding:20px 14px;position:sticky;top:0;height:100vh;overflow:auto}.brand{display:flex;align-items:center;gap:12px;padding:6px 10px 21px;border-bottom:1px solid rgba(255,255,255,.14)}.brand-mark{width:40px;height:40px;border-radius:13px;background:linear-gradient(135deg,#21a976,#076544);display:grid;place-items:center;font-weight:900;color:#fff;box-shadow:0 7px 19px rgba(0,0,0,.2)}.brand strong{font-size:15px;letter-spacing:.2px;display:block}.brand small{color:#a8c4b3}.nav-section{margin-top:20px}.nav-label{font-size:10px;letter-spacing:1.2px;text-transform:uppercase;color:#8fad9b;font-weight:800;padding:0 10px 7px}.nav-link{display:flex;align-items:center;gap:11px;padding:9px 10px;margin:2px 0;border-radius:10px;color:#c9dbd0;font-weight:600;font-size:13px;transition:.16s}.nav-link:hover,.nav-link.active{background:rgba(47,174,122,.2);color:white}.nav-icon{width:20px;text-align:center;color:#a8d8bd}.sidebar-footer{margin-top:22px;padding:12px 10px;border-top:1px solid rgba(255,255,255,.14);font-size:11px;color:#9bb7a5}.main{min-width:0}.topbar{height:72px;background:rgba(255,255,255,.9);backdrop-filter:blur(12px);border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 30px;position:sticky;top:0;z-index:5}.topbar h1{margin:0;font-size:18px;letter-spacing:-.3px}.topbar .who{display:flex;align-items:center;gap:13px;color:var(--muted);font-size:12px}.content{max-width:1480px;margin:auto;padding:26px 30px 56px}.eyebrow{font-size:11px;text-transform:uppercase;letter-spacing:1.3px;font-weight:800;color:var(--green)}.page-title{font-size:27px;line-height:1.2;letter-spacing:-.7px;margin:5px 0;color:var(--ink)}.page-subtitle{color:var(--muted);margin:0 0 22px}.card{background:var(--white);border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);padding:18px}.grid{display:grid;gap:14px}.metric-grid{grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:18px}.metric-card{padding:17px 18px;display:flex;align-items:center;gap:13px}.metric-icon{width:42px;height:42px;border-radius:14px;background:#e7f3eb;color:var(--green);display:grid;place-items:center;font-size:19px}.metric-label{font-size:11px;color:var(--muted);font-weight:700}.metric-value{font-size:25px;font-weight:900;line-height:1.1;margin-top:3px}.section-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px}.section-head h2{font-size:16px;margin:0}.button{display:inline-flex;align-items:center;justify-content:center;gap:8px;background:var(--green);color:#fff;padding:9px 13px;border:0;border-radius:10px;font-weight:800;font-size:12px;cursor:pointer}.button:hover{background:var(--green-dark)}.button.secondary{background:#edf4ef;color:var(--green);border:1px solid var(--line)}.button.danger{background:#fff0ef;color:var(--red);border:1px solid #f2cbc8}.button.small{padding:6px 9px;font-size:11px}.toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}.search{display:flex;gap:8px;flex:1;max-width:560px}.input,.select,.textarea{width:100%;background:#fff;border:1px solid #ccd9d0;border-radius:10px;padding:10px 11px;color:var(--ink);outline:0}.input:focus,.select:focus,.textarea:focus{border-color:#2c9b70;box-shadow:0 0 0 3px rgba(44,155,112,.12)}.textarea{min-height:125px;resize:vertical}.table-wrap{overflow:auto;border:1px solid var(--line);border-radius:12px}table{width:100%;border-collapse:collapse;min-width:720px}th{font-size:10px;text-transform:uppercase;letter-spacing:.7px;color:#75867d;background:#f7faf7;text-align:left;padding:11px 12px;white-space:nowrap}td{padding:12px;border-top:1px solid #edf1ee;font-size:12px;vertical-align:middle}td strong{font-size:12px}.muted{color:var(--muted)}.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px}.badge{display:inline-flex;padding:4px 8px;border-radius:100px;background:#eff3f0;color:#58675f;font-size:10px;font-weight:800}.badge.green{background:#e6f5ec;color:#08734f}.badge.gold{background:#fff4d9;color:#855e00}.badge.red{background:#ffedeb;color:#ae2c25}.row-actions{display:flex;gap:6px;align-items:center;white-space:nowrap}.inline-form{display:inline}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.field{display:grid;gap:6px}.field.full{grid-column:1/-1}.field label{font-size:12px;font-weight:800}.field-help{font-size:10px;color:var(--muted)}.checkline{display:flex;align-items:center;gap:10px;padding:9px 0}.flash{padding:11px 14px;border-radius:11px;margin-bottom:15px;background:#e7f5ec;color:#0a6849;border:1px solid #c6e6d2;font-size:12px;font-weight:700}.flash.error{background:#fff0ef;color:#aa2921;border-color:#f2cbc8}.errors{color:#ad2921;font-size:11px}.pagination{display:flex;justify-content:space-between;align-items:center;margin-top:13px;font-size:11px;color:var(--muted)}.link{color:var(--green);font-weight:800}.quick-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.quick-link{display:flex;align-items:center;justify-content:space-between;padding:15px;border:1px solid var(--line);border-radius:13px;background:#fff}.quick-link:hover{border-color:#87bea1;transform:translateY(-1px)}.quick-link small{display:block;color:var(--muted);margin-top:3px}.detail-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.detail-row{display:flex;justify-content:space-between;gap:14px;padding:9px 0;border-bottom:1px solid #edf1ee;font-size:12px}.detail-row:last-child{border-bottom:0}.danger-zone{border-color:#efc3c0}.mobile-menu{display:none}
        @media(max-width:1100px){.shell{grid-template-columns:220px minmax(0,1fr)}.content{padding:22px}.metric-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.quick-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:760px){.shell{display:block}.sidebar{position:fixed;left:-285px;top:0;width:260px;z-index:20;transition:left .2s;box-shadow:var(--shadow)}.sidebar.open{left:0}.mobile-menu{display:inline-grid;place-items:center;width:36px;height:36px;background:#edf4ef;border:0;border-radius:10px;margin-right:10px;color:var(--green)}.topbar{height:62px;padding:0 14px}.topbar h1{font-size:15px}.topbar .who span{display:none}.content{padding:18px 13px 35px}.page-title{font-size:23px}.metric-grid{gap:9px}.metric-card{padding:13px;gap:9px}.metric-value{font-size:21px}.metric-icon{width:35px;height:35px}.quick-grid,.detail-grid{grid-template-columns:1fr}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.toolbar{align-items:stretch;flex-direction:column}.search{max-width:none}.card{padding:14px}}
        .tl-dialog-backdrop{position:fixed;inset:0;z-index:80;display:grid;place-items:center;padding:20px;background:rgba(16,47,35,.46);backdrop-filter:blur(3px);animation:tl-dialog-fade .16s ease-out}
        .tl-dialog{width:100%;max-width:440px;background:var(--white);border:1px solid var(--line);border-radius:18px;box-shadow:0 24px 60px rgba(16,47,35,.26);padding:22px;animation:tl-dialog-pop .18s ease-out}
        .tl-dialog-title{margin:0;font-size:17px;letter-spacing:-.3px;color:var(--ink)}
        .tl-dialog-body{display:grid;gap:14px;margin-top:12px}
        .tl-dialog-message{margin:0;color:var(--muted);font-size:12.5px;line-height:1.55}
        .tl-dialog-detail{margin:0;color:var(--muted);font-size:11.5px;line-height:1.5}
        .tl-dialog-field{display:grid;gap:6px}
        .tl-dialog-label{font-size:12px;font-weight:800;color:var(--ink)}
        .tl-dialog-help{font-size:10.5px;color:var(--muted);line-height:1.45}
        .tl-dialog-help.is-error{color:var(--red);font-weight:700}
        .tl-dialog .input.is-invalid{border-color:#e3aaa5;box-shadow:0 0 0 3px rgba(180,35,24,.10)}
        .tl-dialog-actions{display:flex;justify-content:flex-end;gap:9px;margin-top:2px}
        @keyframes tl-dialog-fade{from{opacity:0}to{opacity:1}}
        @keyframes tl-dialog-pop{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:none}}
        @media(max-width:520px){.tl-dialog{padding:18px}.tl-dialog-actions{flex-direction:column-reverse}.tl-dialog-actions .button{width:100%}}
        .tl-dialog.is-wide{max-width:min(1080px,96vw)}
        .tl-dialog-content{margin-top:12px}
        .tl-proof{display:grid;gap:10px}
        .tl-proof-toolbar{display:flex;align-items:center;gap:7px;flex-wrap:wrap}
        .tl-proof-zoom{min-width:40px;text-align:center;font-size:11px;font-weight:800;color:var(--muted)}
        .tl-proof-actions{margin-left:auto;display:flex;align-items:center;gap:7px}
        .tl-proof-frame{display:grid;place-items:center;overflow:auto;max-height:70vh;padding:10px;border:1px solid var(--line);border-radius:14px;background:#0f231b}
        .tl-proof-img{display:block;max-width:100%;max-height:68vh;border-radius:8px;background:#fff}
        .tl-proof-fallback{margin:0;padding:30px 12px;color:#e4efe9;font-size:12.5px;line-height:1.6;text-align:center}
        .tl-proof-caption{margin:0;font-size:11px;color:var(--muted)}
    </style>
    @stack('head')
</head>
<body>
@php
    $admin = $admin ?? auth('admin')->user();
@endphp
<div class="shell">
    <aside class="sidebar" id="adminSidebar">
        <a class="brand" href="{{ route('admin.dashboard') }}"><span class="brand-mark"><img src="{{ asset('web/icons/Icon-192.png') }}" style="width:100%;" /></span><span><strong>TL Store</strong><small>Administration</small></span></a>
        @php
            $role = (string) ($admin->role ?? '');
            $groups = [
                'Workspace' => ['admin.dashboard' => 'Overview', 'admin.users.index' => 'Users', 'admin.app-usage.index' => 'App usage', 'admin.admins.index' => 'Admin accounts', 'admin.holidays.index' => 'Public holidays'],
                'Marketplace' => [
                    'apps' => 'App catalog',
                    'admin.review-campaigns.index' => 'Review campaigns',
                    'ads' => 'Ads listings',
                    // Platform-run share tasks: the row the app shows above the
                    // task tabs, paid from the bonus wallet.
                    'sponsored-tasks' => 'Sponsored tasks',
                    // Who took part, and where a waiting proof is decided.
                    'sponsored-submissions' => 'Sponsored submissions',
                ],
                'Packages & rewards' => ['admin.subscription-groups.index' => 'Subscription groups', 'subscription-plans' => 'Subscription plans', 'package-addons' => 'Package addons', 'rank-levels' => 'Ranking levels', 'referrals' => 'Referrals'],
                'Moderation' => ['admin.reviews.index' => 'App reviews', 'admin.ad-shares.index' => 'Ad shares', 'social-follow-activity' => 'Social follow rewards', 'admin.deposits.index' => 'Manual deposits', 'admin.gateway-payments.index' => 'Gateway payments', 'admin.gateway-balances.index' => 'Gateway balances', 'admin.withdrawals.index' => 'Withdrawals', 'admin.campaigns.index' => 'Campaign requests', 'app-reports' => 'App reports', 'admin.support-tickets.index' => 'Support tickets'],
                'Platform content' => ['review-questions' => 'Review questions', 'review-templates' => 'Question templates', 'announcements' => 'Announcements', 'faqs' => 'FAQs', 'testimonials' => 'Testimonials', 'legal-documents' => 'Privacy & terms', 'admin.notifications.index' => 'Email & notification templates', 'admin.telegram.index' => 'Telegram messaging'],
                'Configuration' => ['admin.settings.index' => 'System settings', 'admin.payment-options.index' => 'Deposit methods', 'admin.withdrawal-options.index' => 'Withdrawal methods', 'banks' => 'Banks', 'countries' => 'Countries', 'regions' => 'Regions', 'region-countries' => 'Region coverage', 'admin.social-platforms.index' => 'Social platforms', 'app-versions' => 'App versions', 'admin.exchange-rates.index' => 'Exchange rates', 'vtu-orders' => 'VAS orders', 'audit-logs' => 'Audit log'],
            ];
            // Which sidebar link needs which capability. The rules themselves
            // live in config/admin_permissions.php, shared with the routes.
            $navAreas = [
                'admin.dashboard' => 'dashboard',
                'admin.users.index' => 'users',
                'admin.app-usage.index' => 'app-usage',
                'admin.admins.index' => 'admins',
                'admin.holidays.index' => 'holidays',
                'apps' => 'content',
                'ads' => 'content',
                'sponsored-tasks' => 'content',
                'sponsored-submissions' => 'content',
                'admin.subscription-groups.index' => 'content',
                'subscription-plans' => 'content',
                'package-addons' => 'content',
                'review-questions' => 'content',
                'review-templates' => 'content',
                'announcements' => 'content',
                'faqs' => 'content',
                'testimonials' => 'content',
                'legal-documents' => 'content',
                'countries' => 'content',
                'regions' => 'content',
                'region-countries' => 'content',
                'app-versions' => 'content',
                'rank-levels' => 'content.rank-levels',
                'referrals' => 'operations',
                'audit-logs' => 'operations',
                'vtu-orders' => 'operations',
                'admin.exchange-rates.index' => 'exchange-rates',
                'admin.reviews.index' => 'moderation.reviews',
                'admin.ad-shares.index' => 'moderation.social',
                'social-follow-activity' => 'moderation.social',
                'app-reports' => 'moderation.reports',
                'admin.deposits.index' => 'moderation.deposits',
                'banks' => 'payment-options',
                'admin.gateway-payments.index' => 'gateway-payments',
                'admin.gateway-balances.index' => 'gateway-balances',
                'admin.withdrawals.index' => 'withdrawals',
                'admin.campaigns.index' => 'campaigns',
                'admin.support-tickets.index' => 'support',
                'admin.notifications.index' => 'notifications',
                'admin.telegram.index' => 'telegram',
                'admin.settings.index' => 'settings',
                'admin.payment-options.index' => 'payment-options',
                'admin.withdrawal-options.index' => 'withdrawal-options',
                'admin.social-platforms.index' => 'social-platforms',
                'admin.review-campaigns.index' => 'review-campaigns',
            ];
            $module = request()->route('module');
        @endphp
        @foreach($groups as $group => $links)
            @php $visible = collect($links)->filter(fn ($label, $key) => isset($navAreas[$key]) && \App\Features\Admin\Support\AdminPermissions::allows($role, $navAreas[$key])); @endphp
            @if($visible->isNotEmpty())
                <div class="nav-section"><div class="nav-label">{{ $group }}</div>
                    @foreach($visible as $key => $label)
                        @if($key === 'admin.dashboard')
                            <a class="nav-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}" href="{{ route('admin.dashboard') }}"><span class="nav-icon">⌂</span>{{ $label }}</a>
                        @elseif($key === 'admin.support-tickets.index')
                            <a class="nav-link {{ request()->routeIs('admin.support-tickets.*') ? 'active' : '' }}" href="{{ route('admin.support-tickets.index') }}"><span class="nav-icon">✉</span>{{ $label }}</a>
                        @elseif($key === 'admin.notifications.index')
                            <a class="nav-link {{ request()->routeIs('admin.notifications.*') ? 'active' : '' }}" href="{{ route('admin.notifications.index') }}"><span class="nav-icon">✉</span>{{ $label }}</a>
                        @elseif($key === 'admin.telegram.index')
                            <a class="nav-link {{ request()->routeIs('admin.telegram.*') ? 'active' : '' }}" href="{{ route('admin.telegram.index') }}"><span class="nav-icon">➤</span>{{ $label }}</a>
                        @elseif($key === 'admin.users.index')
                            <a class="nav-link {{ request()->routeIs('admin.users.*') ? 'active' : '' }}" href="{{ route('admin.users.index') }}"><span class="nav-icon">♙</span>{{ $label }}</a>
                        @elseif($key === 'admin.app-usage.index')
                            <a class="nav-link {{ request()->routeIs('admin.app-usage.*') ? 'active' : '' }}" href="{{ route('admin.app-usage.index') }}"><span class="nav-icon">◱</span>{{ $label }}</a>
                        @elseif($key === 'admin.admins.index')
                            <a class="nav-link {{ request()->routeIs('admin.admins.*') ? 'active' : '' }}" href="{{ route('admin.admins.index') }}"><span class="nav-icon">♙</span>{{ $label }}</a>
                        @elseif($key === 'admin.holidays.index')
                            <a class="nav-link {{ request()->routeIs('admin.holidays.*') ? 'active' : '' }}" href="{{ route('admin.holidays.index') }}"><span class="nav-icon">☀</span>{{ $label }}</a>
                        @elseif($key === 'admin.subscription-groups.index')
                            <a class="nav-link {{ request()->routeIs('admin.subscription-groups.*') ? 'active' : '' }}" href="{{ route('admin.subscription-groups.index') }}"><span class="nav-icon">▤</span>{{ $label }}</a>
                        @elseif($key === 'admin.reviews.index')
                            <a class="nav-link {{ request()->routeIs('admin.reviews.*') ? 'active' : '' }}" href="{{ route('admin.reviews.index') }}"><span class="nav-icon">✓</span>{{ $label }}</a>
                        @elseif($key === 'admin.ad-shares.index')
                            <a class="nav-link {{ request()->routeIs('admin.ad-shares.*') ? 'active' : '' }}" href="{{ route('admin.ad-shares.index') }}"><span class="nav-icon">↗</span>{{ $label }}</a>
                        @elseif($key === 'admin.exchange-rates.index')
                            <a class="nav-link {{ request()->routeIs('admin.exchange-rates.*') ? 'active' : '' }}" href="{{ route('admin.exchange-rates.index') }}"><span class="nav-icon">⇄</span>{{ $label }}</a>
                        @elseif($key === 'admin.deposits.index')
                            <a class="nav-link {{ request()->routeIs('admin.deposits.*') ? 'active' : '' }}" href="{{ route('admin.deposits.index') }}"><span class="nav-icon">＋</span>{{ $label }}</a>
                        @elseif($key === 'admin.review-campaigns.index')
                            <a class="nav-link {{ request()->routeIs('admin.review-campaigns.*') ? 'active' : '' }}" href="{{ route('admin.review-campaigns.index') }}"><span class="nav-icon">☑</span>{{ $label }}</a>
                        @elseif($key === 'admin.social-platforms.index')
                            <a class="nav-link {{ request()->routeIs('admin.social-platforms.*') ? 'active' : '' }}" href="{{ route('admin.social-platforms.index') }}"><span class="nav-icon">◈</span>{{ $label }}</a>
                        @elseif($key === 'admin.settings.index')
                            <a class="nav-link {{ request()->routeIs('admin.settings.*') ? 'active' : '' }}" href="{{ route('admin.settings.index') }}"><span class="nav-icon">⚙</span>{{ $label }}</a>
                        @elseif($key === 'admin.withdrawals.index')
                            <a class="nav-link {{ request()->routeIs('admin.withdrawals.*') ? 'active' : '' }}" href="{{ route('admin.withdrawals.index') }}"><span class="nav-icon">↙</span>{{ $label }}</a>
                        @elseif($key === 'admin.campaigns.index')
                            <a class="nav-link {{ request()->routeIs('admin.campaigns.*') ? 'active' : '' }}" href="{{ route('admin.campaigns.index') }}"><span class="nav-icon">◈</span>{{ $label }}</a>
                        @elseif($key === 'admin.payment-options.index')
                            <a class="nav-link {{ request()->routeIs('admin.payment-options.*') ? 'active' : '' }}" href="{{ route('admin.payment-options.index') }}"><span class="nav-icon">⇩</span>{{ $label }}</a>
                        @elseif($key === 'admin.withdrawal-options.index')
                            <a class="nav-link {{ request()->routeIs('admin.withdrawal-options.*') ? 'active' : '' }}" href="{{ route('admin.withdrawal-options.index') }}"><span class="nav-icon">⇧</span>{{ $label }}</a>
                        @elseif($key === 'admin.gateway-payments.index')
                            <a class="nav-link {{ request()->routeIs('admin.gateway-payments.*') ? 'active' : '' }}" href="{{ route('admin.gateway-payments.index') }}"><span class="nav-icon">₦</span>{{ $label }}</a>
                        @elseif($key === 'admin.gateway-balances.index')
                            <a class="nav-link {{ request()->routeIs('admin.gateway-balances.*') ? 'active' : '' }}" href="{{ route('admin.gateway-balances.index') }}"><span class="nav-icon">◫</span>{{ $label }}</a>
                        @elseif(in_array($key, ['apps', 'ads', 'sponsored-tasks', 'sponsored-submissions', 'subscription-plans', 'package-addons', 'review-templates', 'review-questions', 'app-versions', 'rank-levels'], true))
                            <a class="nav-link {{ request()->routeIs('admin.console.*') && request()->route('resource') === $key ? 'active' : '' }}" href="{{ route('admin.console.index', $key) }}"><span class="nav-icon">{{ match($key) {'apps'=>'▣','ads'=>'◈','sponsored-tasks'=>'✦','sponsored-submissions'=>'⚑','subscription-plans'=>'◫','package-addons'=>'◧','review-templates'=>'☰','review-questions'=>'☑','app-versions'=>'⇪','rank-levels'=>'★'} }}</span>{{ $label }}</a>
                        @else
                            <a class="nav-link {{ $module === $key ? 'active' : '' }}" href="{{ route('admin.modules.index', $key) }}"><span class="nav-icon">{{ match($key) {'apps'=>'▣','ads'=>'◈','system-settings'=>'⚙','audit-logs'=>'☷',default=>'·'} }}</span>{{ $label }}</a>
                        @endif
                    @endforeach
                </div>
            @endif
        @endforeach
        <div class="sidebar-footer">Admin Console · {{ now()->format('Y') }}<br>All sensitive changes are audited.</div>
    </aside>
    <main class="main">
        <header class="topbar">
            <div style="display:flex;align-items:center"><button class="mobile-menu" onclick="document.getElementById('adminSidebar').classList.toggle('open')" aria-label="Open menu">☰</button><h1>{{ $title ?? 'Overview' }}</h1></div>
            <div class="who"><span>{{ $admin?->full_name ?? 'Administrator' }} · {{ str_replace('_',' ', $admin?->role ?? '') }}</span><form method="POST" action="{{ route('admin.logout') }}">@csrf<button class="button secondary small" type="submit">Sign out</button></form></div>
        </header>
        <section class="content">
            @if(session('success'))<div class="flash">{{ session('success') }}</div>@endif
            @if($errors->any())<div class="flash error">{{ $errors->first() }}</div>@endif
            @yield('content')
        </section>
    </main>
</div>
<script>
    // Where this console lives (ADMIN_PATH). Page scripts must never hard-code /admin.
    window.TL_ADMIN_PATH = @json(\App\Features\Admin\Support\AdminPath::base());
</script>
<script src="{{ versioned_asset('js/admin/dialogs.js') }}"></script>
<script src="{{ versioned_asset('js/admin/proof-preview.js') }}"></script>
@stack('scripts')
</body>
</html>
