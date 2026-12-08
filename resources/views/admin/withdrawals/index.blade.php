@extends('admin.layout', ['title' => 'Withdrawals'])

@push('head')
<style>
    .wd-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .wd-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .wd-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px;margin-bottom:14px}
    .wd-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .wd-search span{color:#7d9086;font-size:15px}
    .wd-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .wd-chips{display:flex;flex-wrap:wrap;gap:7px}
    .wd-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .wd-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .wd-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .wd-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .wd-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .wd-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .wd-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .wd-filters select,.wd-filters input[type="date"]{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px;max-width:180px}
    .wd-filters select:focus,.wd-filters input:focus{outline:0}
    .wd-filters label.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .wd-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 2px 10px;font-size:12px;color:var(--muted)}
    .wd-summary label{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700}
    .wd-summary select{width:auto;padding:5px 8px;border-radius:8px;font-size:11px;border:1px solid var(--line);background:#fff}
    .wd-table-card{padding:0;overflow:hidden}
    .wd-table{min-width:900px}
    .wd-table tbody tr{cursor:pointer;transition:background .12s}
    .wd-table tbody tr:hover{background:#f7fbf8}
    .wd-table tbody tr.is-busy{opacity:.55;pointer-events:none}
    .wd-table td strong{font-size:12px}
    .wd-user{display:block}
    .wd-user small{display:block;color:var(--muted);font-size:10px;font-weight:600;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wd-amount{font-weight:900;letter-spacing:-.2px;font-variant-numeric:tabular-nums}
    .wd-row-actions{display:flex;gap:6px;justify-content:flex-end;white-space:nowrap}
    .wd-empty{text-align:center;padding:48px 18px;color:var(--muted)}
    .wd-empty-icon{display:inline-grid;place-items:center;width:52px;height:52px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:21px;margin-bottom:10px}
    .wd-empty h3{margin:0;color:var(--ink);font-size:15px}
    .wd-empty p{margin:6px 0 0;font-size:12px}
    .wd-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .wd-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .wd-drawer-panel{position:relative;width:min(620px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:wd-slide .18s ease-out}
    @keyframes wd-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .wd-drawer-head{display:flex;align-items:flex-start;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .wd-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:18px;font-weight:900;flex:0 0 auto}
    .wd-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .wd-drawer-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .wd-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer}
    .wd-drawer-body{flex:1;overflow:auto;padding:16px 18px 26px;display:flex;flex-direction:column;gap:16px}
    .wd-panel{border:1px solid var(--line);border-radius:13px;padding:13px 14px;background:#fff}
    .wd-panel h4{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .wd-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
    .wd-fact span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .wd-fact strong{display:block;margin-top:2px;font-size:12px;font-weight:800;overflow-wrap:anywhere}
    .wd-kv{display:grid;grid-template-columns:120px minmax(0,1fr);gap:8px;font-size:12px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .wd-kv:last-child{border-bottom:0}
    .wd-kv span{color:var(--muted);font-weight:700;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10px;padding-top:2px;overflow-wrap:anywhere}
    .wd-kv strong{font-weight:700;overflow-wrap:anywhere}
    .wd-mini{width:100%;border-collapse:collapse;font-size:11px}
    .wd-mini th{font-size:9px;padding:7px 6px}
    .wd-mini td{padding:7px 6px}
    .wd-activity{display:flex;flex-direction:column;gap:7px;font-size:11px}
    .wd-activity div{display:flex;justify-content:space-between;gap:10px;border-bottom:1px solid #edf1ee;padding-bottom:6px}
    .wd-activity span{color:var(--muted)}
    .wd-drawer-foot{display:flex;justify-content:flex-end;align-items:center;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .wd-drawer-foot .wd-foot-note{margin-right:auto;font-size:10px;color:var(--muted);max-width:260px;line-height:1.4}
    .wd-modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:18px}
    .wd-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.5);backdrop-filter:blur(3px)}
    .wd-modal-card{position:relative;width:min(440px,100%);background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(9,34,23,.3);display:flex;flex-direction:column;gap:12px}
    .wd-modal-card h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .wd-modal-card p{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .wd-modal-card .field{gap:5px}
    .wd-modal-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
    .wd-auto-note{display:flex;align-items:center;gap:10px;flex-wrap:wrap;border:1px solid #cfe5d8;background:#f3faf6;border-radius:12px;padding:9px 13px;margin:-4px 0 14px;font-size:11px;color:#2c6150}
    .wd-auto-note strong{color:var(--ink)}
    .wd-auto-note.is-off{border-color:#f0d9a6;background:#fdf7e8;color:#7a5a12}
    .wd-bulk{display:flex;align-items:center;gap:9px;flex-wrap:wrap;padding:10px 13px;margin-bottom:12px;border:1px solid #a9cfbb;background:#f2faf6;border-radius:13px}
    .wd-bulk strong{font-size:12px;color:var(--green-dark)}
    .wd-bulk .wd-bulk-spacer{flex:1}
    .wd-check{width:34px;text-align:center}
    .wd-check input{width:15px;height:15px;accent-color:var(--green);cursor:pointer}
    .wd-table tbody tr.is-selected{background:#eef8f2}
    .wd-auto-tag{display:inline-block;margin-top:4px;font-size:9px;font-weight:900;letter-spacing:.5px;text-transform:uppercase;color:#8a6d1f;background:#fdf3d8;border-radius:999px;padding:2px 7px}
    .wd-auto-tag.is-failed{color:#8d2a20;background:#fbe6e4}
    .wd-auto-tag.is-paid{color:#0b6b47;background:#e2f4e9}
    .button.is-blocked{opacity:.6;border-style:dashed;cursor:help}
    .button.is-blocked:hover{opacity:.85}
    .wd-auto-blocked{margin-top:4px;max-width:230px;font-size:10px;font-weight:700;line-height:1.35;color:#8a6d1f;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:help}
    .wd-bulk-warn{flex-basis:100%;font-size:11px;font-weight:700;color:#8a6d1f;background:#fdf3d8;border:1px solid #f0d9a6;border-radius:9px;padding:6px 9px}
    .wd-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:340px}
    .wd-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:760px){.wd-facts{grid-template-columns:1fr}.wd-filters{width:100%}.wd-filters label{flex:1 1 44%}.wd-drawer-panel{width:100%}.wd-row-actions{flex-wrap:wrap;justify-content:flex-start}}
</style>
@endpush

@section('content')
<div class="wd-hero">
    <div>
        <div class="eyebrow">Finance</div>
        <h2 class="page-title">Withdrawals</h2>
        <p class="page-subtitle">Review payout requests, verify the payout details and settle them against the wallet ledger.</p>
    </div>
    <div class="wd-hero-actions">
        <a class="button secondary" href="{{ route('admin.withdrawal-options.index') }}">Withdrawal methods</a>
        <button type="button" class="button secondary" id="wdRefresh">↻ Refresh</button>
    </div>
</div>

<div class="grid metric-grid" id="wdStats" aria-live="polite"></div>

<div class="wd-auto-note{{ ($autoPay['enabled'] && $autoPay['available']) ? '' : ' is-off' }}" id="wdAutoNote">
    @if ($autoPay['enabled'] && $autoPay['available'])
        <strong>Auto pay is on</strong>
        <span>{{ $autoPay['provider'] }} · {{ $autoPay['rules'] }} · up to {{ $autoPay['max_batch'] }} requests per run</span>
        <span class="muted">A refused payout stays in <em>processing</em> with the provider's reason, ready to retry.</span>
    @elseif (! $autoPay['enabled'])
        <strong>Auto pay is off</strong>
        <span>An administrator turned automatic payouts off in System settings → Withdrawals. Manual actions are unaffected.</span>
    @else
        <strong>Auto pay needs a provider</strong>
        <span>Save a payout provider key on System settings → API keys &amp; secrets. Until then, payouts are manual.</span>
    @endif
</div>

<div class="wd-bulk" id="wdBulk" hidden>
    <strong id="wdBulkCount">0 selected</strong>
    <span class="muted" id="wdBulkHint"></span>
    <span class="wd-bulk-spacer"></span>
    <button type="button" class="button secondary small" data-wd-bulk="processing" hidden>Mark processing</button>
    <button type="button" class="button secondary small" data-wd-bulk="download" hidden>Download Excel</button>
    <button type="button" class="button small" data-wd-bulk="paid" hidden>Mark paid</button>
    <button type="button" class="button secondary small" data-wd-bulk="download-processing" hidden>Download &amp; mark processing</button>
    <button type="button" class="button secondary small" data-wd-bulk="download-paid" hidden>Download &amp; mark paid</button>
    <button type="button" class="button small" data-wd-bulk="auto-pay" hidden>Auto pay all</button>
    <button type="button" class="button danger small" data-wd-bulk="reject" hidden>Reject</button>
    <button type="button" class="button secondary small" data-wd-bulk="clear">Clear</button>
    <span class="wd-bulk-warn" id="wdBulkAutoReason" hidden></span>
</div>

<div class="card wd-toolbar">
    <label class="wd-search">
        <span aria-hidden="true">⌕</span>
        <input id="wdSearch" type="search" placeholder="Search user, email, payout reference or request number…" autocomplete="off">
    </label>
    <div class="wd-chips" id="wdStatusChips"></div>
    <div class="wd-filters" id="wdFilters">
        <label data-filter-wrap="method">Method
            <select id="wdMethod">
                <option value="">All methods</option>
                @foreach($methods as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="currency">Currency
            <select id="wdCurrency">
                <option value="">All currencies</option>
                @foreach($currencies as $currency)
                    <option value="{{ $currency }}">{{ $currency }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="from">From <input type="date" id="wdFrom"></label>
        <label data-filter-wrap="to">To <input type="date" id="wdTo"></label>
        <label data-filter-wrap="sort">Sort
            <select id="wdSort">
                <option value="newest">Newest request</option>
                <option value="oldest">Oldest request</option>
                <option value="amount">Largest payout</option>
                <option value="amount_low">Smallest payout</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="wdReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="wd-summary">
    <span class="badge" id="wdCount">Loading…</span>
    <label>Show
        <select id="wdPerPage">
            <option value="25">25</option>
            <option value="50">50</option>
            <option value="100">100</option>
        </select>
    </label>
</div>

<div class="card wd-table-card">
    <div class="table-wrap">
        <table class="wd-table">
            <thead>
                <tr>
                    <th class="wd-check"><input type="checkbox" id="wdSelectAll" aria-label="Select all on this page"></th>
                    <th>Request</th>
                    <th>User</th>
                    <th>Payout</th>
                    <th>Method</th>
                    <th>Status</th>
                    <th>Requested</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="wdRows"></tbody>
        </table>
    </div>
    <div class="wd-empty" id="wdEmpty" hidden>
        <span class="wd-empty-icon">↙</span>
        <h3>No withdrawals match these filters</h3>
        <p>Clear the filters or pick another status to see older requests.</p>
    </div>
</div>

<div class="pagination" id="wdPager" hidden>
    <span id="wdRange"></span>
    <div style="display:flex;align-items:center;gap:8px">
        <button type="button" class="button secondary small" data-wd-page="prev">← Previous</button>
        <span class="badge" id="wdPageLabel"></span>
        <button type="button" class="button secondary small" data-wd-page="next">Next →</button>
    </div>
</div>

<div class="wd-drawer" id="wdDrawer" hidden>
    <div class="wd-drawer-backdrop" data-wd-close></div>
    <aside class="wd-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="wdDrawerTitle">
        <header class="wd-drawer-head">
            <span class="wd-drawer-icon">↙</span>
            <div>
                <h3 id="wdDrawerTitle">Withdrawal</h3>
                <p id="wdDrawerSubtitle"></p>
            </div>
            <span class="badge" id="wdDrawerBadge" hidden></span>
            <button type="button" class="wd-icon-button" data-wd-close aria-label="Close">✕</button>
        </header>
        <div class="wd-drawer-body" id="wdDrawerBody"></div>
        <footer class="wd-drawer-foot">
            <span class="wd-foot-note" id="wdFootNote"></span>
            <button type="button" class="button secondary" id="wdPayoutStatus" hidden>Payout status</button>
            <button type="button" class="button danger" id="wdReject" hidden>Reject</button>
            <button type="button" class="button" id="wdAutoPay" hidden>Auto pay</button>
            <button type="button" class="button" id="wdMarkPaid" hidden>Mark paid</button>
            <button type="button" class="button secondary" data-wd-close>Close</button>
        </footer>
    </aside>
</div>

<div class="wd-modal" id="wdConfirm" hidden>
    <div class="wd-modal-backdrop" data-wd-cancel></div>
    <div class="wd-modal-card" role="dialog" aria-modal="true" aria-labelledby="wdConfirmTitle">
        <h3 id="wdConfirmTitle"></h3>
        <p id="wdConfirmCopy"></p>
        <div class="field" id="wdConfirmField">
            <label for="wdConfirmInput" id="wdConfirmLabel"></label>
            <input class="input" id="wdConfirmInput" autocomplete="off">
            <textarea class="textarea" id="wdConfirmText" style="min-height:88px" hidden></textarea>
            <span class="field-help" id="wdConfirmHelp"></span>
        </div>
        <p class="errors" id="wdConfirmError" hidden></p>
        <div class="wd-modal-foot">
            <button type="button" class="button secondary" data-wd-cancel>Cancel</button>
            <button type="button" class="button" id="wdConfirmSubmit">Confirm</button>
        </div>
    </div>
</div>

<div class="wd-toast" id="wdToast" hidden role="status"></div>

<script>
    window.TL_WITHDRAWALS = {
        endpoints: {
            data: @json(route('admin.withdrawals.data')),
            show: @json(route('admin.withdrawals.show', ['withdrawal' => '__id__'])),
            settle: @json(route('admin.withdrawals.settle', ['withdrawal' => '__id__'])),
            bulkProcessing: @json(route('admin.withdrawals.bulk.processing')),
            bulkReject: @json(route('admin.withdrawals.bulk.reject')),
            bulkPaid: @json(route('admin.withdrawals.bulk.paid')),
            download: @json(route('admin.withdrawals.bulk.download')),
            autoPay: @json(route('admin.withdrawals.auto_pay', ['withdrawal' => '__id__'])),
            autoPayAll: @json(route('admin.withdrawals.auto_pay.all')),
            payoutStatus: @json(route('admin.withdrawals.payout_status', ['withdrawal' => '__id__']))
        },
        statuses: @json($statuses),
        autoPay: @json($autoPay)
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/withdrawals.js') }}"></script>
@endpush
