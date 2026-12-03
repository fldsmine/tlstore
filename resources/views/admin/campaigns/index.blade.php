@extends('admin.layout', ['title' => 'Campaign requests'])

@push('head')
<style>
    .cp-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .cp-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .cp-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px;margin-bottom:14px}
    .cp-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .cp-search span{color:#7d9086;font-size:15px}
    .cp-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .cp-chips{display:flex;flex-wrap:wrap;gap:7px}
    .cp-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .cp-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .cp-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .cp-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .cp-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .cp-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .cp-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .cp-filters select,.cp-filters input[type="date"]{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px;max-width:180px}
    .cp-filters select:focus,.cp-filters input:focus{outline:0}
    .cp-filters label.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .cp-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 2px 10px;font-size:12px;color:var(--muted)}
    .cp-summary label{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700}
    .cp-summary select{width:auto;padding:5px 8px;border-radius:8px;font-size:11px;border:1px solid var(--line);background:#fff}
    .cp-table-card{padding:0;overflow:hidden}
    .cp-table{min-width:900px}
    .cp-table tbody tr{cursor:pointer;transition:background .12s}
    .cp-table tbody tr:hover{background:#f7fbf8}
    .cp-table tbody tr.is-busy{opacity:.55;pointer-events:none}
    .cp-table td strong{font-size:12px}
    .cp-user{display:block}
    .cp-user small{display:block;color:var(--muted);font-size:10px;font-weight:600;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cp-amount{font-weight:900;letter-spacing:-.2px;font-variant-numeric:tabular-nums}
    .cp-row-actions{display:flex;gap:6px;justify-content:flex-end;white-space:nowrap}
    .cp-empty{text-align:center;padding:48px 18px;color:var(--muted)}
    .cp-empty-icon{display:inline-grid;place-items:center;width:52px;height:52px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:21px;margin-bottom:10px}
    .cp-empty h3{margin:0;color:var(--ink);font-size:15px}
    .cp-empty p{margin:6px 0 0;font-size:12px}
    .cp-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .cp-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .cp-drawer-panel{position:relative;width:min(620px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:cp-slide .18s ease-out}
    @keyframes cp-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .cp-drawer-head{display:flex;align-items:flex-start;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .cp-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:18px;font-weight:900;flex:0 0 auto}
    .cp-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .cp-drawer-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .cp-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer}
    .cp-drawer-body{flex:1;overflow:auto;padding:16px 18px 26px;display:flex;flex-direction:column;gap:16px}
    .cp-panel{border:1px solid var(--line);border-radius:13px;padding:13px 14px;background:#fff}
    .cp-panel h4{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .cp-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
    .cp-fact span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .cp-fact strong{display:block;margin-top:2px;font-size:12px;font-weight:800;overflow-wrap:anywhere}
    .cp-kv{display:grid;grid-template-columns:120px minmax(0,1fr);gap:8px;font-size:12px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .cp-kv:last-child{border-bottom:0}
    .cp-kv span{color:var(--muted);font-weight:700;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10px;padding-top:2px;overflow-wrap:anywhere}
    .cp-kv strong{font-weight:700;overflow-wrap:anywhere}
    .cp-mini{width:100%;border-collapse:collapse;font-size:11px}
    .cp-mini th{font-size:9px;padding:7px 6px}
    .cp-mini td{padding:7px 6px}
    .cp-activity{display:flex;flex-direction:column;gap:7px;font-size:11px}
    .cp-activity div{display:flex;justify-content:space-between;gap:10px;border-bottom:1px solid #edf1ee;padding-bottom:6px}
    .cp-activity span{color:var(--muted)}
    .cp-drawer-foot{display:flex;justify-content:flex-end;align-items:center;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .cp-drawer-foot .cp-foot-note{margin-right:auto;font-size:10px;color:var(--muted);max-width:260px;line-height:1.4}
    .cp-modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:18px}
    .cp-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.5);backdrop-filter:blur(3px)}
    .cp-modal-card{position:relative;width:min(440px,100%);background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(9,34,23,.3);display:flex;flex-direction:column;gap:12px}
    .cp-modal-card h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .cp-modal-card p{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .cp-modal-card .field{gap:5px}
    .cp-modal-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
    .cp-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:340px}
    .cp-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:760px){.cp-facts{grid-template-columns:1fr}.cp-filters{width:100%}.cp-filters label{flex:1 1 44%}.cp-drawer-panel{width:100%}.cp-row-actions{flex-wrap:wrap;justify-content:flex-start}}

    .cp-budget strong{font-weight:900}
    .cp-budget small{display:block;color:var(--muted);font-size:10px;font-weight:600}
    .cp-target{display:block;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--green);font-size:11px;font-weight:700}
    .cp-flow{display:flex;flex-wrap:wrap;gap:8px;font-size:11px}
    .cp-flow div{flex:1 1 44%;border:1px solid #edf1ee;border-radius:10px;padding:8px 10px;background:#fbfdfb}
    .cp-flow span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .cp-flow strong{display:block;margin-top:2px;font-size:12px}
    .cp-net{color:var(--green)}
    .cp-warn{color:#8a5a08}
</style>
@endpush

@section('content')
<div class="cp-hero">
    <div>
        <div class="eyebrow">Moderation</div>
        <h2 class="page-title">Campaign requests</h2>
        <p class="page-subtitle">Review what users asked to promote, check the budget split and publish approved campaigns as live tasks.</p>
    </div>
    <div class="cp-hero-actions">
        <a class="button secondary" href="{{ route('admin.console.index', 'ads') }}">Live campaigns</a>
        <a class="button secondary" href="{{ route('admin.settings.index') }}">Campaign pricing</a>
        <button type="button" class="button secondary" id="cpRefresh">&#8635; Refresh</button>
    </div>
</div>

<div class="grid metric-grid" id="cpStats" aria-live="polite"></div>

<div class="card cp-toolbar">
    <label class="cp-search">
        <span aria-hidden="true">&#9906;</span>
        <input id="cpSearch" type="search" placeholder="Search campaign, target link, user or order number…" autocomplete="off">
    </label>
    <div class="cp-chips" id="cpStatusChips"></div>
    <div class="cp-filters" id="cpFilters">
        <label data-filter-wrap="platform">Platform
            <select id="cpPlatform">
                <option value="">All platforms</option>
                @foreach($platforms as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="from">From <input type="date" id="cpFrom"></label>
        <label data-filter-wrap="to">To <input type="date" id="cpTo"></label>
        <label data-filter-wrap="sort">Sort
            <select id="cpSort">
                <option value="newest">Newest request</option>
                <option value="oldest">Oldest request</option>
                <option value="amount">Largest budget</option>
                <option value="amount_low">Smallest budget</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="cpReset" hidden>&#10005; Clear filters</button>
    </div>
</div>

<div class="cp-summary">
    <span class="badge" id="cpCount">Loading…</span>
    <label>Show
        <select id="cpPerPage">
            <option value="25">25</option>
            <option value="50">50</option>
            <option value="100">100</option>
        </select>
    </label>
</div>

<div class="card cp-table-card">
    <div class="table-wrap">
        <table class="cp-table">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Requester</th>
                    <th>Campaign</th>
                    <th>Budget</th>
                    <th>Status</th>
                    <th>Requested</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="cpRows"></tbody>
        </table>
    </div>
    <div class="cp-empty" id="cpEmpty" hidden>
        <span class="cp-empty-icon">&#9672;</span>
        <h3>No campaign requests match these filters</h3>
        <p>Clear the filters or pick another status to see older requests.</p>
    </div>
</div>

<div class="pagination" id="cpPager" hidden>
    <span id="cpRange"></span>
    <div style="display:flex;align-items:center;gap:8px">
        <button type="button" class="button secondary small" data-cp-page="prev">← Previous</button>
        <span class="badge" id="cpPageLabel"></span>
        <button type="button" class="button secondary small" data-cp-page="next">Next →</button>
    </div>
</div>

<div class="cp-drawer" id="cpDrawer" hidden>
    <div class="cp-drawer-backdrop" data-cp-close></div>
    <aside class="cp-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="cpDrawerTitle">
        <header class="cp-drawer-head">
            <span class="cp-drawer-icon">&#9672;</span>
            <div>
                <h3 id="cpDrawerTitle">Campaign request</h3>
                <p id="cpDrawerSubtitle"></p>
            </div>
            <span class="badge" id="cpDrawerBadge" hidden></span>
            <button type="button" class="cp-icon-button" data-cp-close aria-label="Close">&#10005;</button>
        </header>
        <div class="cp-drawer-body" id="cpDrawerBody"></div>
        <footer class="cp-drawer-foot">
            <span class="cp-foot-note" id="cpFootNote"></span>
            <button type="button" class="button danger" id="cpReject" hidden>Reject &amp; refund</button>
            <button type="button" class="button" id="cpApprove" hidden>Approve campaign</button>
            <button type="button" class="button secondary" data-cp-close>Close</button>
        </footer>
    </aside>
</div>

<div class="cp-modal" id="cpConfirm" hidden>
    <div class="cp-modal-backdrop" data-cp-cancel></div>
    <div class="cp-modal-card" role="dialog" aria-modal="true" aria-labelledby="cpConfirmTitle">
        <h3 id="cpConfirmTitle"></h3>
        <p id="cpConfirmCopy"></p>
        <div class="field">
            <label for="cpConfirmText" id="cpConfirmLabel"></label>
            <textarea class="textarea" id="cpConfirmText" style="min-height:88px"></textarea>
            <span class="field-help" id="cpConfirmHelp"></span>
        </div>
        <p class="errors" id="cpConfirmError" hidden></p>
        <div class="cp-modal-foot">
            <button type="button" class="button secondary" data-cp-cancel>Cancel</button>
            <button type="button" class="button" id="cpConfirmSubmit">Confirm</button>
        </div>
    </div>
</div>

<div class="cp-toast" id="cpToast" hidden role="status"></div>

<script>
    window.TL_CAMPAIGNS = {
        endpoints: {
            data: @json(route('admin.campaigns.data')),
            show: @json(route('admin.campaigns.show', ['order' => '__id__'])),
            decide: @json(route('admin.campaigns.decide', ['order' => '__id__']))
        },
        statuses: @json($statuses)
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/campaigns.js') }}"></script>
@endpush
