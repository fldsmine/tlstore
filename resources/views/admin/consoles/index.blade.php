@extends('admin.layout', ['title' => $definition['label']])

@push('head')
<style>
    .console-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .console-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .console-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px}
    .console-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .console-search span{color:#7d9086;font-size:15px}
    .console-search input{border:0;background:transparent;padding:10px 0;flex:1}
    .console-search input:focus{outline:0;box-shadow:none;border-color:transparent}
    .console-filter-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .console-filter{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 6px 4px 11px;font-size:11px;font-weight:800;color:var(--muted)}
    .console-filter select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 4px;max-width:190px}
    .console-filter select:focus{outline:0}
    .console-filter.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .console-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:16px 2px 10px;font-size:12px;color:var(--muted)}
    .console-perpage{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700}
    .console-perpage select{width:auto;padding:5px 8px;border-radius:8px;font-size:11px}
    .console-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
    .console-card{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);padding:16px;display:flex;flex-direction:column;gap:13px;transition:border-color .15s,transform .15s}
    .console-card:hover{border-color:#a9cfbb;transform:translateY(-2px)}
    .console-card.is-busy{opacity:.6;pointer-events:none}
    .console-card-top{display:flex;align-items:flex-start;gap:11px}
    .console-media{width:46px;height:46px;border-radius:13px;background:linear-gradient(135deg,#e6f5ec,#d3ecdd);color:var(--green);display:grid;place-items:center;font-weight:900;font-size:14px;overflow:hidden;flex:0 0 auto;border:1px solid #d9ebe1}
    .console-media img{width:100%;height:100%;object-fit:cover;display:block}
    .console-id{min-width:0;flex:1}
    .console-id h3{margin:0;font-size:14px;font-weight:900;letter-spacing:-.2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .console-id p{margin:3px 0 0;font-size:11px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .console-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;background:#f8faf8;border:1px solid #edf2ee;border-radius:13px;padding:11px 12px}
    .console-fact span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .console-fact strong{display:block;margin-top:2px;font-size:12px;font-weight:800;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .console-progress{height:6px;border-radius:99px;background:#e8efea;overflow:hidden}
    .console-progress i{display:block;height:100%;background:linear-gradient(90deg,#0a8659,#3bbd85);border-radius:99px}
    .console-progress-label{display:flex;justify-content:space-between;font-size:10px;font-weight:800;color:var(--muted);margin-top:4px}
    .console-card-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto;padding-top:4px}
    .console-toggle-group{display:flex;flex-wrap:wrap;gap:6px}
    .console-grid[aria-busy="true"]{opacity:.55;pointer-events:none;transition:opacity .15s}
    .console-toggle{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:5px 10px;font-size:10px;font-weight:900;cursor:pointer;transition:.15s}
    .console-toggle i{width:7px;height:7px;border-radius:50%;background:#c3d0c8;display:inline-block}
    .console-toggle.is-on{background:#e9f7ef;border-color:#bfe3cd;color:#08683f}
    .console-toggle.is-on i{background:#12a266;box-shadow:0 0 0 3px rgba(18,162,102,.15)}
    .console-toggle:hover{border-color:#8dc2a5}
    .console-empty{text-align:center;padding:52px 18px;border:1px dashed #cbdcd2;border-radius:16px;background:#fff;color:var(--muted)}
    .console-empty-icon{display:inline-grid;place-items:center;width:54px;height:54px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:22px;margin-bottom:10px}
    .console-empty h3{margin:0;color:var(--ink);font-size:15px}
    .console-empty p{margin:6px 0 0;font-size:12px}
    .console-pager-controls{display:flex;align-items:center;gap:8px}
    .console-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .console-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .console-drawer-panel{position:relative;width:min(560px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:console-slide .18s ease-out}
    @keyframes console-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .console-drawer-head{display:flex;align-items:center;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .console-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:18px;font-weight:900}
    .console-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .console-drawer-head p{margin:2px 0 0;font-size:11px}
    .console-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer}
    .console-icon-button:hover{color:var(--ink)}
    .console-drawer-form{display:flex;flex-direction:column;flex:1;min-height:0}
    .console-drawer-body{flex:1;overflow:auto;padding:16px 18px 22px;display:flex;flex-direction:column;gap:16px}
    .console-fieldset{display:flex;flex-direction:column;gap:11px}
    .console-fieldset-title{font-size:10px;letter-spacing:1.1px;text-transform:uppercase;font-weight:900;color:var(--green);border-bottom:1px solid #e6efe9;padding-bottom:6px}
    .console-field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
    .console-field-full{grid-column:1/-1}
    .console-switch{display:flex;align-items:flex-start;gap:10px;padding:10px 11px;border:1px solid var(--line);border-radius:11px;background:#f9fbf9}
    .console-switch input{margin-top:2px;width:16px;height:16px;accent-color:var(--green)}
    .console-switch strong{display:block;font-size:12px}
    .console-switch small{color:var(--muted);font-size:10px}
    .console-drawer-foot{display:flex;align-items:center;justify-content:flex-end;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb}
    .console-advanced{margin-right:auto;font-size:11px;font-weight:800;color:var(--green)}
    .console-code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px;line-height:1.55;min-height:110px}
    .console-card-foot .row-actions{flex-wrap:wrap;justify-content:flex-end}
    .console-advanced:hover{text-decoration:underline}
    .console-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:340px}
    .console-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:1180px){.console-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.console-grid{grid-template-columns:1fr}.console-field-grid{grid-template-columns:1fr}.console-hero-actions{width:100%}.console-hero-actions .button{flex:1}.console-drawer-panel{width:100%}}
</style>
@endpush

@section('content')
<div class="console-hero">
    <div>
        <div class="eyebrow">{{ $definition['eyebrow'] }}</div>
        <h2 class="page-title">{{ $definition['title'] }}</h2>
        <p class="page-subtitle">{{ $definition['subtitle'] }}</p>
    </div>
    <div class="console-hero-actions">
        <button type="button" class="button secondary" data-console-refresh>↻ Refresh</button>
        @if($definition['creatable'])
            <button type="button" class="button" data-console-create>＋ New {{ $definition['noun'] }}</button>
        @endif
    </div>
</div>

<noscript><div class="flash error">This console loads its records with JavaScript. Enable JavaScript to search, filter and edit these records.</div></noscript>

<div class="grid metric-grid" id="consoleStats" aria-live="polite"></div>

<div class="card console-toolbar">
    <label class="console-search">
        <span aria-hidden="true">⌕</span>
        <input id="consoleSearch" type="search" class="input" placeholder="{{ $definition['searchPlaceholder'] }}" autocomplete="off">
    </label>
    <div class="console-filter-row" id="consoleFilters"></div>
</div>

<div class="console-summary">
    <span class="badge" id="consoleCount">Loading…</span>
    <label class="console-perpage">Show
        <select id="consolePerPage" class="select">
            <option value="12">12</option>
            <option value="24">24</option>
            <option value="48">48</option>
        </select>
    </label>
</div>

<div id="consoleGrid" class="console-grid" aria-live="polite"></div>

<div id="consoleEmpty" class="console-empty" hidden>
    <span class="console-empty-icon">{{ $definition['icon'] }}</span>
    <h3>No matching records</h3>
    <p>Adjust the search or filters, or create a new {{ $definition['noun'] }}.</p>
</div>

<div class="pagination" id="consolePager" hidden>
    <span id="consoleRange"></span>
    <div class="console-pager-controls">
        <button type="button" class="button secondary small" data-console-page="prev">← Previous</button>
        <span class="badge" id="consolePageLabel"></span>
        <button type="button" class="button secondary small" data-console-page="next">Next →</button>
    </div>
</div>

<div class="console-drawer" id="consoleDrawer" hidden>
    <div class="console-drawer-backdrop" data-console-close></div>
    <aside class="console-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="consoleDrawerTitle">
        <header class="console-drawer-head">
            <span class="console-drawer-icon">{{ $definition['icon'] }}</span>
            <div>
                <h3 id="consoleDrawerTitle">Edit</h3>
                <p class="muted" id="consoleDrawerSubtitle"></p>
            </div>
            <button type="button" class="console-icon-button" data-console-close aria-label="Close editor">✕</button>
        </header>
        <form class="console-drawer-form" id="consoleForm" novalidate>
            <div class="console-drawer-body">
                <div id="consoleFormFields"></div>
                <p class="errors" id="consoleFormError" hidden></p>
            </div>
            <footer class="console-drawer-foot">
                <a class="console-advanced" id="consoleAdvanced" href="#" target="_blank" rel="noopener" hidden>Advanced fields &amp; uploads ↗</a>
                <button type="button" class="button secondary" data-console-close>Cancel</button>
                <button type="submit" class="button" id="consoleSave">Save changes</button>
            </footer>
        </form>
    </aside>
</div>

<div class="console-toast" id="consoleToast" hidden role="status"></div>

<script>
    window.TL_CONSOLE = @json($definition);
    window.TL_CONSOLE_FOCUS = {{ $focus }};
</script>
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/consoles.js') }}"></script>
@endpush
