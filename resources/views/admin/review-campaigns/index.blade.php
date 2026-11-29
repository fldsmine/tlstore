@extends('admin.layout', ['title' => 'Review campaigns'])

@push('head')
@include('admin.partials.card-catalog-styles')
<style>
    .rc-progress{height:7px;border-radius:999px;background:#e8efe9;overflow:hidden}
    .rc-progress span{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,#0a8659,#39a97a)}
    .rc-progress.is-full span{background:linear-gradient(90deg,#b98a17,#e5ae2e)}
    .rc-progress-meta{display:flex;justify-content:space-between;font-size:10px;font-weight:800;color:var(--muted);margin-top:4px}
    .rc-meta{display:flex;flex-wrap:wrap;gap:10px;font-size:10px;color:var(--muted);font-weight:700}
    .rc-meta span{display:inline-flex;align-items:center;gap:4px}
    .rc-live-dot{width:7px;height:7px;border-radius:50%;background:#39a97a;box-shadow:0 0 0 3px rgba(57,169,122,.16)}
    .rc-modal{position:fixed;inset:0;z-index:45;display:grid;place-items:center;padding:18px}
    .rc-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.52);backdrop-filter:blur(3px)}
    .rc-modal-panel{position:relative;width:min(1000px,100%);max-height:min(92vh,900px);background:#fff;border-radius:18px;box-shadow:0 28px 70px rgba(9,34,23,.32);display:flex;flex-direction:column;overflow:hidden;animation:rc-pop .16s ease-out}
    .rc-modal-panel.is-narrow{width:min(760px,100%)}
    @keyframes rc-pop{from{transform:translateY(10px) scale(.99);opacity:.4}to{transform:none;opacity:1}}
    .rc-modal-head{display:flex;align-items:flex-start;gap:12px;padding:16px 18px;border-bottom:1px solid var(--line);background:#fbfdfb}
    .rc-modal-icon{width:42px;height:42px;border-radius:13px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:17px;font-weight:900;flex:0 0 auto;overflow:hidden}
    .rc-modal-icon img{width:100%;height:100%;object-fit:contain;background:#fff}
    .rc-modal-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .rc-modal-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .rc-modal-body{flex:1;overflow:auto;padding:16px 18px 24px}
    .rc-modal-foot{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 18px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .rc-loading{display:flex;align-items:center;gap:10px;padding:38px 10px;color:var(--muted);font-size:12px;font-weight:700;justify-content:center}
    .rc-spinner{width:16px;height:16px;border:2px solid #cfe0d5;border-top-color:var(--green);border-radius:50%;animation:rc-spin .7s linear infinite}
    @keyframes rc-spin{to{transform:rotate(360deg)}}
</style>
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Marketplace · Reviews</div>
        <h2 class="page-title">Review campaigns</h2>
        <p class="page-subtitle">Every paid review programme, its budget and slots, and a full report of the reviews submitted against it.</p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.modules.index', 'review-moderation') }}">Review queue</a>
        <a class="button" href="{{ route('admin.review-campaigns.create') }}">+ New campaign</a>
    </div>
</div>

<div class="grid metric-grid" id="rcStats" aria-live="polite"></div>

<div class="card opt-toolbar">
    <label class="opt-search">
        <span aria-hidden="true">⌕</span>
        <input id="rcSearch" type="search" placeholder="Search app, developer, campaign key, owner or location…" autocomplete="off">
    </label>
    <div class="opt-chips" id="rcStatusChips"></div>
    <div class="opt-filters" id="rcFilters">
        <label data-filter-wrap="app_id">App
            <select id="rcApp">
                <option value="">Any app</option>
                @foreach($apps as $app)
                    <option value="{{ $app['id'] }}">{{ $app['name'] }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="currency">Currency
            <select id="rcCurrency">
                <option value="">Any currency</option>
            </select>
        </label>
        <label data-filter-wrap="sort">Sort
            <select id="rcSort">
                <option value="newest">Newest first</option>
                <option value="oldest">Oldest first</option>
                <option value="app">App A–Z</option>
                <option value="budget">Largest budget</option>
                <option value="reward">Highest reward</option>
                <option value="slots">Most slots filled</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="rcReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="opt-summary">
    <span class="badge" id="rcCount">Loading…</span>
    <span class="muted" style="font-size:11px">Open <strong>Report</strong> on a campaign to see its budget, slots and every submitted review — each review opens its own report.</span>
</div>

<div class="opt-grid" id="rcCards"></div>

<div class="opt-empty card" id="rcEmpty" hidden>
    <span class="opt-empty-icon">◈</span>
    <h3>No campaigns match these filters</h3>
    <p>Clear the filters, or create the first review campaign.</p>
</div>

<div class="pagination" id="rcPager" hidden>
    <span id="rcRange"></span>
    <div style="display:flex;align-items:center;gap:8px">
        <select id="rcPerPage" class="select" style="width:auto;padding:5px 8px;font-size:11px">
            <option value="12">12 per page</option>
            <option value="24">24 per page</option>
            <option value="48">48 per page</option>
        </select>
        <button type="button" class="button secondary small" data-rc-page="prev">← Previous</button>
        <span class="badge" id="rcPageLabel"></span>
        <button type="button" class="button secondary small" data-rc-page="next">Next →</button>
    </div>
</div>

<div class="rc-modal" id="rcReport" hidden>
    <div class="rc-modal-backdrop" data-rc-close-report></div>
    <div class="rc-modal-panel" role="dialog" aria-modal="true" aria-labelledby="rcReportTitle">
        <header class="rc-modal-head">
            <span class="rc-modal-icon" id="rcReportIcon">◈</span>
            <div style="flex:1;min-width:0">
                <h3 id="rcReportTitle">Campaign report</h3>
                <p id="rcReportSubtitle">Budget, slots and submitted reviews</p>
            </div>
            <button type="button" class="opt-icon-button" data-rc-close-report aria-label="Close">✕</button>
        </header>
        <div class="rc-modal-body" id="rcReportBody">
            <div class="rc-loading"><span class="rc-spinner"></span>Loading the report…</div>
        </div>
        <footer class="rc-modal-foot">
            <span class="muted" style="font-size:10px" id="rcReportNote"></span>
            <div style="display:flex;gap:8px">
                <a class="button secondary small" id="rcReportEdit" href="#">Edit campaign</a>
                <button type="button" class="button secondary small" data-rc-close-report>Close</button>
            </div>
        </footer>
    </div>
</div>

<div class="rc-modal" id="rcReview" hidden>
    <div class="rc-modal-backdrop" data-rc-close-review></div>
    <div class="rc-modal-panel is-narrow" role="dialog" aria-modal="true" aria-labelledby="rcReviewTitle">
        <header class="rc-modal-head">
            <span class="rc-modal-icon" id="rcReviewIcon">☑</span>
            <div style="flex:1;min-width:0">
                <h3 id="rcReviewTitle">Review</h3>
                <p id="rcReviewSubtitle">Answers, decision and risk signals</p>
            </div>
            <button type="button" class="opt-icon-button" data-rc-close-review aria-label="Close">✕</button>
        </header>
        <div class="rc-modal-body" id="rcReviewBody">
            <div class="rc-loading"><span class="rc-spinner"></span>Loading the review…</div>
        </div>
        <footer class="rc-modal-foot">
            <span class="muted" style="font-size:10px">Reviews are decided in the moderation queue.</span>
            <div style="display:flex;gap:8px">
                <a class="button secondary small" href="{{ route('admin.modules.index', 'review-moderation') }}">Open review queue</a>
                <button type="button" class="button secondary small" data-rc-close-review>Close</button>
            </div>
        </footer>
    </div>
</div>

<div class="opt-toast" id="rcToast" hidden role="status"></div>

<script>
    window.TL_REVIEW_CAMPAIGNS = {
        endpoints: {
            data: @json(route('admin.review-campaigns.data')),
            report: @json(route('admin.review-campaigns.report', ['campaign' => '__id__'])),
            review: @json(route('admin.review-campaigns.review', ['campaign' => '__id__', 'submission' => '__review__'])),
            toggle: @json(route('admin.review-campaigns.toggle', ['campaign' => '__id__'])),
            edit: @json(route('admin.review-campaigns.edit', ['campaign' => '__id__']))
        },
        statuses: @json($statuses)
    };
</script>
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/review-campaigns.js') }}"></script>
@endpush
