@extends('admin.layout', ['title' => 'Exchange rates'])

@push('head')
<style>
    .ex-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:14px}
    .ex-hero-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
    .ex-base{display:flex;align-items:center;gap:7px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .ex-base select{border:0;background:transparent;font-size:12px;font-weight:800;color:var(--ink);padding:5px 2px}
    .ex-base select:focus{outline:0}
    .ex-status{display:flex;align-items:center;gap:12px;padding:12px 15px;border-radius:14px;border:1px solid #cfe6d9;background:#f3faf6;margin-bottom:16px;font-size:12px;color:#1c4a35}
    .ex-status.is-warn{border-color:#f0d5a8;background:#fff9ee;color:#7a5310}
    .ex-status.is-bad{border-color:#f2cbc8;background:#fff2f1;color:#8c2b23}
    .ex-status-icon{width:34px;height:34px;border-radius:11px;background:rgba(255,255,255,.7);display:grid;place-items:center;font-size:16px;flex:0 0 auto}
    .ex-status strong{display:block;font-size:12px}
    .ex-status small{display:block;font-size:11px;opacity:.85;margin-top:2px}
    .ex-status .button{margin-left:auto;flex:0 0 auto}
    .ex-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px;margin-bottom:14px}
    .ex-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .ex-search span{color:#7d9086;font-size:15px}
    .ex-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .ex-chips{display:flex;flex-wrap:wrap;gap:7px}
    .ex-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .ex-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .ex-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .ex-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .ex-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .ex-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .ex-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .ex-filters select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px}
    .ex-filters select:focus{outline:0}
    .ex-board{display:grid;grid-template-columns:repeat(auto-fill,minmax(268px,1fr));gap:14px}
    .ex-tile{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:0 12px 35px rgba(19,45,35,.06);padding:15px 16px;display:flex;flex-direction:column;gap:9px;cursor:pointer;transition:transform .14s,border-color .14s}
    .ex-tile:hover{transform:translateY(-2px);border-color:#9dcbb4}
    .ex-tile.is-manual{border-color:#ecd39b;background:linear-gradient(180deg,#fffdf7,#fff)}
    .ex-tile.is-stale{border-color:#f0c6c2}
    .ex-tile-head{display:flex;align-items:center;gap:8px}
    .ex-code{font-size:15px;font-weight:900;letter-spacing:.4px}
    .ex-tile-head .badge{margin-left:auto}
    .ex-flag{font-size:10px;font-weight:900;color:#8c2b23;background:#fff0ef;border-radius:999px;padding:3px 8px}
    .ex-rate{display:flex;align-items:baseline;gap:6px;flex-wrap:wrap}
    .ex-rate small{font-size:10px;letter-spacing:.6px;text-transform:uppercase;color:var(--muted);font-weight:900}
    .ex-rate strong{font-size:26px;letter-spacing:-1px;font-variant-numeric:tabular-nums}
    .ex-rate span{font-size:11px;font-weight:800;color:var(--muted)}
    .ex-inverse{font-size:10.5px;color:var(--muted);font-weight:700;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
    .ex-meta{font-size:10.5px;color:var(--muted);font-weight:600;display:flex;flex-wrap:wrap;gap:5px;align-items:center}
    .ex-note{font-size:10.5px;color:#7a5310;background:#fff8e8;border:1px solid #f2e0b6;border-radius:9px;padding:5px 8px;overflow-wrap:anywhere}
    .ex-tile-foot{display:flex;gap:6px;margin-top:2px}
    .ex-tile-foot .button{flex:1}
    .ex-empty{text-align:center;padding:48px 18px;color:var(--muted);grid-column:1/-1}
    .ex-empty-icon{display:inline-grid;place-items:center;width:52px;height:52px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:21px;margin-bottom:10px}
    .ex-empty h3{margin:0;color:var(--ink);font-size:15px}
    .ex-empty p{margin:6px 0 0;font-size:12px}
    .ex-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .ex-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.44);backdrop-filter:blur(2px)}
    .ex-drawer-panel{position:relative;width:min(560px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:ex-slide .18s ease-out}
    @keyframes ex-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .ex-drawer-head{display:flex;align-items:flex-start;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .ex-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:17px;font-weight:900;flex:0 0 auto}
    .ex-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .ex-drawer-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .ex-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer;flex:0 0 auto}
    .ex-drawer-body{flex:1;overflow:auto;padding:16px 18px 24px;display:flex;flex-direction:column;gap:15px}
    .ex-panel{border:1px solid var(--line);border-radius:13px;padding:13px 14px;background:#fff}
    .ex-panel h4{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .ex-kv{display:grid;grid-template-columns:120px minmax(0,1fr);gap:8px;font-size:12px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .ex-kv:last-child{border-bottom:0}
    .ex-kv span{color:var(--muted);font-weight:700;font-size:10px;padding-top:2px}
    .ex-kv strong{font-weight:700;overflow-wrap:anywhere}
    .ex-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
    .ex-form .field.full{grid-column:1/-1}
    .ex-form .field{gap:5px}
    .ex-form .field label{font-size:10px;letter-spacing:.4px;text-transform:uppercase;color:var(--muted)}
    .ex-form .input,.ex-form .select,.ex-form .textarea{font-variant-numeric:tabular-nums}
    .ex-hint{font-size:10.5px;color:var(--muted);line-height:1.5}
    .ex-hint b{color:var(--ink)}
    .ex-form-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:2px}
    .ex-timeline{display:flex;flex-direction:column;gap:0}
    .ex-event{display:grid;grid-template-columns:1fr auto;gap:8px;padding:9px 0;border-bottom:1px solid #edf1ee;font-size:11.5px}
    .ex-event:last-child{border-bottom:0}
    .ex-event strong{font-variant-numeric:tabular-nums}
    .ex-event small{display:block;color:var(--muted);font-size:10px;font-weight:600;margin-top:2px}
    .ex-event .badge{align-self:flex-start}
    .ex-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:400px}
    .ex-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:760px){.ex-board{grid-template-columns:1fr}.ex-form{grid-template-columns:1fr}.ex-drawer-panel{width:100%}.ex-status{flex-wrap:wrap}.ex-status .button{margin-left:0;width:100%}}
</style>
@endpush

@section('content')
<div class="ex-hero">
    <div>
        <div class="eyebrow">Money</div>
        <h2 class="page-title">Exchange rates</h2>
        <p class="page-subtitle">The rates the store converts prices with. Reload the live feed, or type a rate yourself when the feed is late, down or wrong — every change is a dated snapshot, and the newest one wins.</p>
    </div>
    <div class="ex-hero-actions">
        <label class="ex-base">Base
            <select id="exBase" aria-label="Base currency">
                @foreach($config['bases'] as $base)
                    <option value="{{ $base }}" @selected($base === $config['base'])>{{ $base }}</option>
                @endforeach
            </select>
        </label>
        <button type="button" class="button secondary" id="exManualOpen">✎ Manual rate</button>
        <button type="button" class="button" id="exReload">↻ Reload live rates</button>
    </div>
</div>

<div class="ex-status" id="exStatus" aria-live="polite">
    <span class="ex-status-icon">⇄</span>
    <div><strong>Checking the live feed…</strong><small>Rates load as soon as the page finishes opening.</small></div>
</div>

<div class="grid metric-grid" id="exStats" aria-live="polite"></div>

<div class="card ex-toolbar">
    <label class="ex-search">
        <span aria-hidden="true">⌕</span>
        <input id="exSearch" type="search" placeholder="Search currency, note or the admin who edited it…" autocomplete="off" aria-label="Search currencies">
    </label>
    <div class="ex-chips" id="exChips"></div>
    <div class="ex-filters">
        <label>Sort
            <select id="exSort">
                <option value="currency">Currency A–Z</option>
                <option value="rate">Highest rate</option>
                <option value="updated">Recently updated</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="exReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="ex-board" id="exBoard" aria-live="polite"></div>

<div class="ex-empty" id="exEmpty" hidden>
    <span class="ex-empty-icon">⇄</span>
    <h3>No rates match these filters</h3>
    <p>Clear the search, reload the live feed, or add a manual rate for the pair you need.</p>
</div>

<div class="ex-drawer" id="exDrawer" hidden>
    <div class="ex-drawer-backdrop" data-ex-close></div>
    <aside class="ex-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="exDrawerTitle">
        <header class="ex-drawer-head">
            <span class="ex-drawer-icon">⇄</span>
            <div>
                <h3 id="exDrawerTitle">Exchange rate</h3>
                <p id="exDrawerSubtitle"></p>
            </div>
            <span class="badge" id="exDrawerBadge" hidden></span>
            <button type="button" class="ex-icon-button" data-ex-close aria-label="Close">✕</button>
        </header>
        <div class="ex-drawer-body" id="exDrawerBody"></div>
    </aside>
</div>

<div class="ex-toast" id="exToast" hidden role="status"></div>

<script>
    window.TL_FX = @json($config);
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/exchange-rates.js') }}"></script>
@endpush
