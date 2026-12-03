@extends('admin.layout')
@section('content')
<style>
    .usr-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:16px}
    .usr-stat{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);padding:16px 18px;display:flex;gap:13px;align-items:center}
    .usr-stat-icon{width:42px;height:42px;border-radius:14px;background:#e7f3eb;color:var(--green);display:grid;place-items:center;font-size:19px;flex:none}
    .usr-stat-label{font-size:11px;color:var(--muted);font-weight:700}
    .usr-stat-value{font-size:24px;font-weight:900;line-height:1.1;margin-top:2px}
    .usr-stat-hint{font-size:10px;color:var(--muted);margin-top:3px}
    .usr-toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
    .usr-toolbar .search{flex:1;min-width:240px;max-width:none}
    .usr-toolbar .select{width:auto;min-width:150px}
    .usr-chips{display:flex;gap:6px;flex-wrap:wrap;margin:14px 0 4px}
    .usr-chip{border:1px solid var(--line);background:#fff;color:#58675f;border-radius:100px;padding:7px 11px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;gap:7px;align-items:center;transition:.15s}
    .usr-chip:hover{border-color:#87bea1;color:var(--green)}
    .usr-chip.is-active{background:#e6f5ec;border-color:#b7e2c9;color:#08734f}
    .usr-chip-count{background:#eff3f0;border-radius:100px;padding:1px 7px;font-size:10px;font-weight:800;color:#58675f}
    .usr-chip.is-active .usr-chip-count{background:#fff;color:#08734f}
    .usr-row{cursor:pointer}
    .usr-row:hover td{background:#f7faf7}
    .usr-row:focus-visible{outline:2px solid #2c9b70;outline-offset:-2px}
    .usr-row:focus-visible td{background:#eef7f1}
    .usr-row td a.button{position:relative;z-index:1}
    .usr-who{display:flex;gap:10px;align-items:center;min-width:0}
    .usr-avatar{position:relative;width:36px;height:36px;border-radius:12px;background:#e7f3eb;color:var(--green);display:grid;place-items:center;font-weight:900;font-size:12px;flex:none;overflow:hidden}
    .usr-avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;background:#e7f3eb}
    .usr-who strong{display:block;font-size:12px}
    .usr-who .muted{font-size:11px}
    .usr-wallet{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px}
    .usr-tone-red{color:var(--red)}
    .usr-empty{padding:34px 18px;text-align:center;border:1px dashed var(--line);border-radius:12px;color:var(--muted);font-size:12px}
    .usr-skeleton{height:52px;border-radius:10px;background:linear-gradient(90deg,#f2f6f3 0%,#e8efea 50%,#f2f6f3 100%);background-size:200% 100%;animation:usrShimmer 1.1s linear infinite;margin:6px 0}
    @keyframes usrShimmer{from{background-position:200% 0}to{background-position:-200% 0}}
    .usr-pager{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
    .usr-pager button{border:1px solid var(--line);background:#fff;color:var(--green);border-radius:9px;padding:6px 10px;font-size:11px;font-weight:800;cursor:pointer}
    .usr-pager button[disabled]{opacity:.45;cursor:not-allowed}
    .usr-pager button.is-current{background:#08734f;border-color:#08734f;color:#fff}
    [hidden]{display:none !important}
    .usr-toast{position:fixed;right:20px;bottom:20px;z-index:60;max-width:min(420px,92vw);background:#0f3a2a;color:#eafaef;padding:13px 15px;border-radius:13px;box-shadow:0 18px 40px rgba(9,32,23,.3);font-size:12px;font-weight:700;display:flex;gap:10px;align-items:flex-start}
    .usr-toast.is-error{background:#5d1a14;color:#ffeceb}
    .usr-toast button{background:none;border:0;color:inherit;font-size:15px;line-height:1;cursor:pointer;opacity:.7;padding:0}
    .usr-refresh{display:inline-flex;gap:6px;align-items:center}
    .usr-refresh.is-busy{opacity:.6;pointer-events:none}
    @media(max-width:1100px){.usr-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.usr-stats{grid-template-columns:1fr}.usr-toolbar .select{width:100%}}
</style>

<div class="eyebrow">Administration</div>
<div class="section-head">
    <div>
        <h2 class="page-title">Users</h2>
        <p class="page-subtitle">Search every account, then open a user workspace to manage their profile, wallet, tasks, withdrawals, referrals, notifications and security.</p>
    </div>
    <div class="row-actions">
        <span class="badge" id="usrCount">Loading accounts…</span>
        <button type="button" class="button secondary usr-refresh" id="usrRefresh">↻ Refresh</button>
    </div>
</div>

<div class="usr-stats" id="usrStats">
    <div class="usr-stat"><div class="usr-skeleton" style="width:100%;margin:0"></div></div>
    <div class="usr-stat"><div class="usr-skeleton" style="width:100%;margin:0"></div></div>
    <div class="usr-stat"><div class="usr-skeleton" style="width:100%;margin:0"></div></div>
    <div class="usr-stat"><div class="usr-skeleton" style="width:100%;margin:0"></div></div>
</div>

<section class="card" style="margin-bottom:18px">
    <div class="usr-toolbar">
        <div class="search">
            <input class="input" id="usrSearch" type="search" placeholder="Name, username, email, phone, referral code or user ID" autocomplete="off" aria-label="Search accounts">
        </div>
        <select class="select" id="usrStatus" aria-label="Account status">
            <option value="">Any status</option>
            @foreach($statuses as $status)
                <option value="{{ $status->value }}">{{ str($status->value)->replace('_', ' ')->title() }}</option>
            @endforeach
        </select>
        <select class="select" id="usrCountry" aria-label="Country">
            <option value="">Any country</option>
            @foreach($countries as $country)
                <option value="{{ $country->code }}">{{ $country->name }} ({{ $country->code }})</option>
            @endforeach
        </select>
        <select class="select" id="usrDeleted" aria-label="Deleted accounts">
            <option value="exclude">Hide deleted</option>
            <option value="include">Include deleted</option>
            <option value="only">Only deleted</option>
        </select>
        <select class="select" id="usrSort" aria-label="Sort by">
            @foreach($directory['sorts'] as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
        <select class="select" id="usrPerPage" aria-label="Rows per page">
            <option value="25">25 rows</option>
            <option value="50">50 rows</option>
            <option value="100">100 rows</option>
        </select>
        <button type="button" class="button secondary" id="usrReset">Reset</button>
    </div>
    <div class="usr-chips" id="usrChips" role="group" aria-label="Account state"></div>
    <p class="field-help" style="margin:8px 0 0">Wildcards are escaped in the search. Numeric input also matches the account ID. Chip counts ignore the state filter so you can see what each chip would return.</p>
</section>

<section class="card">
    <div class="section-head">
        <h2>Accounts</h2>
        <span class="muted" style="font-size:11px">Click anywhere on a row (or press Enter) to open the account. Balances are shown per wallet currency.</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>ID</th><th>Account</th><th>Country</th><th>Wallets</th><th>Status</th><th>Records</th><th>Last seen</th><th>Joined</th><th></th></tr>
            </thead>
            <tbody id="usrBody">
                <tr><td colspan="9"><div class="usr-skeleton"></div><div class="usr-skeleton"></div><div class="usr-skeleton"></div></td></tr>
            </tbody>
        </table>
    </div>
    <div class="usr-empty" id="usrEmpty" hidden>No accounts match these filters. Clear the search or reset the chips.</div>
    <div class="pagination">
        <span id="usrRange">Loading…</span>
        <div class="usr-pager" id="usrPager"></div>
    </div>
</section>

<div class="usr-toast" id="usrToast" role="status" aria-live="polite" hidden></div>

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script>
    window.TL_USERS = @json($directory);
</script>
<script src="{{ versioned_asset('js/admin/users.js') }}"></script>
@endpush
@endsection
