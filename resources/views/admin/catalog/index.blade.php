@extends('admin.layout', ['title' => $definition['label']])

@push('head')
<style>
    .cat-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .cat-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .cat-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px}
    .cat-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .cat-search span{color:#7d9086;font-size:15px}
    .cat-search input{border:0;background:transparent;padding:10px 0;flex:1}
    .cat-search input:focus{outline:0;box-shadow:none;border-color:transparent}
    .cat-filter-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .cat-filter{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 6px 4px 11px;font-size:11px;font-weight:800;color:var(--muted)}
    .cat-filter select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 4px;max-width:190px}
    .cat-filter select:focus{outline:0}
    .cat-filter.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .cat-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:16px 2px 10px;font-size:12px;color:var(--muted)}
    .cat-perpage{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700}
    .cat-perpage select{width:auto;padding:5px 8px;border-radius:8px;font-size:11px}
    .cat-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
    .cat-card{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);padding:16px;display:flex;flex-direction:column;gap:13px;transition:border-color .15s,transform .15s}
    .cat-card:hover{border-color:#a9cfbb;transform:translateY(-2px)}
    .cat-card.is-busy{opacity:.6;pointer-events:none}
    .cat-card-top{display:flex;align-items:flex-start;gap:11px}
    .cat-media{width:46px;height:46px;border-radius:13px;background:linear-gradient(135deg,#e6f5ec,#d3ecdd);color:var(--green);display:grid;place-items:center;font-weight:900;font-size:14px;overflow:hidden;flex:0 0 auto;border:1px solid #d9ebe1}
    .cat-media img{width:100%;height:100%;object-fit:cover;display:block}
    .cat-id{min-width:0;flex:1}
    .cat-id h3{margin:0;font-size:14px;font-weight:900;letter-spacing:-.2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cat-id p{margin:3px 0 0;font-size:11px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cat-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;background:#f8faf8;border:1px solid #edf2ee;border-radius:13px;padding:11px 12px}
    .cat-fact span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .cat-fact strong{display:block;margin-top:2px;font-size:12px;font-weight:800;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cat-progress{height:6px;border-radius:99px;background:#e8efea;overflow:hidden}
    .cat-progress i{display:block;height:100%;background:linear-gradient(90deg,#0a8659,#3bbd85);border-radius:99px}
    .cat-progress-label{display:flex;justify-content:space-between;font-size:10px;font-weight:800;color:var(--muted);margin-top:4px}
    .cat-card-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto;padding-top:4px}
    .cat-toggle-group{display:flex;flex-wrap:wrap;gap:6px}
    .cat-grid[aria-busy="true"]{opacity:.55;pointer-events:none;transition:opacity .15s}
    .cat-toggle{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:5px 10px;font-size:10px;font-weight:900;cursor:pointer;transition:.15s}
    .cat-toggle i{width:7px;height:7px;border-radius:50%;background:#c3d0c8;display:inline-block}
    .cat-toggle.is-on{background:#e9f7ef;border-color:#bfe3cd;color:#08683f}
    .cat-toggle.is-on i{background:#12a266;box-shadow:0 0 0 3px rgba(18,162,102,.15)}
    .cat-toggle:hover{border-color:#8dc2a5}
    .cat-empty{text-align:center;padding:52px 18px;border:1px dashed #cbdcd2;border-radius:16px;background:#fff;color:var(--muted)}
    .cat-empty-icon{display:inline-grid;place-items:center;width:54px;height:54px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:22px;margin-bottom:10px}
    .cat-empty h3{margin:0;color:var(--ink);font-size:15px}
    .cat-empty p{margin:6px 0 0;font-size:12px}
    .cat-pager-controls{display:flex;align-items:center;gap:8px}
    .cat-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .cat-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .cat-drawer-panel{position:relative;width:min(560px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:cat-slide .18s ease-out}
    @keyframes cat-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .cat-drawer-head{display:flex;align-items:center;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .cat-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:18px;font-weight:900}
    .cat-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .cat-drawer-head p{margin:2px 0 0;font-size:11px}
    .cat-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer}
    .cat-icon-button:hover{color:var(--ink)}
    .cat-drawer-form{display:flex;flex-direction:column;flex:1;min-height:0}
    .cat-drawer-body{flex:1;overflow:auto;padding:16px 18px 22px;display:flex;flex-direction:column;gap:16px}
    .cat-fieldset{display:flex;flex-direction:column;gap:11px}
    .cat-fieldset-title{font-size:10px;letter-spacing:1.1px;text-transform:uppercase;font-weight:900;color:var(--green);border-bottom:1px solid #e6efe9;padding-bottom:6px}
    .cat-field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
    .cat-field-full{grid-column:1/-1}
    .cat-switch{display:flex;align-items:flex-start;gap:10px;padding:10px 11px;border:1px solid var(--line);border-radius:11px;background:#f9fbf9}
    .cat-switch input{margin-top:2px;width:16px;height:16px;accent-color:var(--green)}
    .cat-switch strong{display:block;font-size:12px}
    .cat-switch small{color:var(--muted);font-size:10px}
    .cat-drawer-foot{display:flex;align-items:center;justify-content:flex-end;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb}
    .cat-advanced{margin-right:auto;font-size:11px;font-weight:800;color:var(--green)}
    .cat-advanced:hover{text-decoration:underline}
    .cat-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:340px}
    .cat-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:1180px){.cat-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.cat-grid{grid-template-columns:1fr}.cat-field-grid{grid-template-columns:1fr}.cat-hero-actions{width:100%}.cat-hero-actions .button{flex:1}.cat-drawer-panel{width:100%}}
</style>
@endpush

@section('content')
<div class="cat-hero">
    <div>
        <div class="eyebrow">{{ $definition['eyebrow'] }}</div>
        <h2 class="page-title">{{ $definition['title'] }}</h2>
        <p class="page-subtitle">{{ $definition['subtitle'] }}</p>
    </div>
    <div class="cat-hero-actions">
        <button type="button" class="button secondary" data-cat-refresh>↻ Refresh</button>
        @if($definition['creatable'])
            <button type="button" class="button" data-cat-create>＋ New {{ $definition['noun'] }}</button>
        @endif
    </div>
</div>

<noscript><div class="flash error">This console loads its records with JavaScript. Enable JavaScript to search, filter and edit this catalog.</div></noscript>

<div class="grid metric-grid" id="catStats" aria-live="polite"></div>

<div class="card cat-toolbar">
    <label class="cat-search">
        <span aria-hidden="true">⌕</span>
        <input id="catSearch" type="search" class="input" placeholder="{{ $definition['searchPlaceholder'] }}" autocomplete="off">
    </label>
    <div class="cat-filter-row" id="catFilters"></div>
</div>

<div class="cat-summary">
    <span class="badge" id="catCount">Loading…</span>
    <label class="cat-perpage">Show
        <select id="catPerPage" class="select">
            <option value="12">12</option>
            <option value="24">24</option>
            <option value="48">48</option>
        </select>
    </label>
</div>

<div id="catGrid" class="cat-grid" aria-live="polite"></div>

<div id="catEmpty" class="cat-empty" hidden>
    <span class="cat-empty-icon">{{ $definition['icon'] }}</span>
    <h3>No matching records</h3>
    <p>Adjust the search or filters, or create a new {{ $definition['noun'] }}.</p>
</div>

<div class="pagination" id="catPager" hidden>
    <span id="catRange"></span>
    <div class="cat-pager-controls">
        <button type="button" class="button secondary small" data-cat-page="prev">← Previous</button>
        <span class="badge" id="catPageLabel"></span>
        <button type="button" class="button secondary small" data-cat-page="next">Next →</button>
    </div>
</div>

<div class="cat-drawer" id="catDrawer" hidden>
    <div class="cat-drawer-backdrop" data-cat-close></div>
    <aside class="cat-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="catDrawerTitle">
        <header class="cat-drawer-head">
            <span class="cat-drawer-icon">{{ $definition['icon'] }}</span>
            <div>
                <h3 id="catDrawerTitle">Edit</h3>
                <p class="muted" id="catDrawerSubtitle"></p>
            </div>
            <button type="button" class="cat-icon-button" data-cat-close aria-label="Close editor">✕</button>
        </header>
        <form class="cat-drawer-form" id="catForm" novalidate>
            <div class="cat-drawer-body">
                <div id="catFormFields"></div>
                <p class="errors" id="catFormError" hidden></p>
            </div>
            <footer class="cat-drawer-foot">
                <a class="cat-advanced" id="catAdvanced" href="#" target="_blank" rel="noopener" hidden>Advanced fields &amp; uploads ↗</a>
                <button type="button" class="button secondary" data-cat-close>Cancel</button>
                <button type="submit" class="button" id="catSave">Save changes</button>
            </footer>
        </form>
    </aside>
</div>

<div class="cat-toast" id="catToast" hidden role="status"></div>

<script>
    window.TL_CATALOG = @json($definition);
    window.TL_CATALOG_FOCUS = {{ $focus }};
</script>
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/catalog.js') }}"></script>
@endpush
