@extends('admin.layout', ['title' => 'Social platforms'])

@push('head')
@include('admin.partials.card-catalog-styles')
<style>
    .opt-currency{display:grid;grid-template-columns:1fr auto;gap:8px;align-items:center}
    .opt-currency .opt-field-note{font-size:10px;color:var(--muted);font-weight:700;white-space:nowrap}
    .opt-avatar{font-size:20px}
</style>
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Rewards · Social follows</div>
        <h2 class="page-title">Social platforms</h2>
        <p class="page-subtitle">The channels users can follow for a one-off reward, how much each follow pays and the currency it is paid in.</p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.modules.index', 'social-follow-activity') }}">Follow activity</a>
        <button type="button" class="button" id="optCreate">+ New platform</button>
    </div>
</div>

<div class="grid metric-grid" id="optStats" aria-live="polite"></div>

<div class="card opt-toolbar">
    <label class="opt-search">
        <span aria-hidden="true">⌕</span>
        <input id="optSearch" type="search" placeholder="Search platform, key, channel link or currency…" autocomplete="off">
    </label>
    <div class="opt-chips" id="optStatusChips"></div>
    <div class="opt-filters" id="optFilters">
        <label data-filter-wrap="currency">Currency
            <select id="optCurrency">
                <option value="">All currencies</option>
                @foreach($currencies as $currency)
                    <option value="{{ $currency['code'] }}">{{ $currency['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="sort">Sort
            <select id="optSort">
                <option value="order">Display order</option>
                <option value="name">Name A–Z</option>
                <option value="reward">Highest reward</option>
                <option value="reward_low">Lowest reward</option>
                <option value="followers">Most follows</option>
                <option value="newest">Newest first</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="optReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="opt-summary">
    <span class="badge" id="optCount">Loading…</span>
    <span class="muted" style="font-size:11px">Paused platforms stay configured but disappear from the app's reward list.</span>
</div>

<div class="opt-grid" id="optCards"></div>

<div class="opt-empty card" id="optEmpty" hidden>
    <span class="opt-empty-icon">◈</span>
    <h3>No platforms match these filters</h3>
    <p>Clear the filters, or add the first channel users can follow for a reward.</p>
</div>

<div class="pagination" id="optPager" hidden>
    <span id="optRange"></span>
    <div style="display:flex;align-items:center;gap:8px">
        <button type="button" class="button secondary small" data-opt-page="prev">← Previous</button>
        <span class="badge" id="optPageLabel"></span>
        <button type="button" class="button secondary small" data-opt-page="next">Next →</button>
    </div>
</div>

<div class="opt-drawer" id="optDrawer" hidden>
    <div class="opt-drawer-backdrop" data-opt-close></div>
    <aside class="opt-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="optDrawerTitle">
        <header class="opt-drawer-head">
            <span class="opt-drawer-icon">◈</span>
            <div>
                <h3 id="optDrawerTitle">New platform</h3>
                <p id="optDrawerSubtitle">Channel, reward and currency</p>
            </div>
            <button type="button" class="opt-icon-button" data-opt-close aria-label="Close">✕</button>
        </header>
        <div class="opt-drawer-body">
            <p class="opt-errors" id="optFormError" hidden></p>

            <section class="opt-section">
                <h4>Platform</h4>
                <div class="opt-form">
                    <label class="field full">Display name
                        <input class="input" id="optName" maxlength="100" placeholder="e.g. TikTok">
                    </label>
                    <label class="field">Platform key
                        <input class="input" id="optKey" maxlength="64" placeholder="e.g. tiktok" autocomplete="off">
                        <span class="opt-hint">Unique machine key the app sends when claiming.</span>
                    </label>
                    <label class="field">Icon
                        <input class="input" id="optIcon" maxlength="64" placeholder="e.g. 🎵">
                        <span class="opt-hint">An emoji or short label shown on the reward card.</span>
                    </label>
                    <label class="field full">Channel URL
                        <input class="input" id="optChannel" maxlength="2048" placeholder="https://tiktok.com/@tlstore">
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Reward</h4>
                <div class="opt-form">
                    <label class="field">Reward per follow
                        <input class="input" id="optReward" type="number" min="0" step="0.01" placeholder="0.50">
                    </label>
                    <label class="field">Currency
                        <select class="input" id="optRewardCurrency">
                            @foreach($currencies as $currency)
                                <option value="{{ $currency['code'] }}" data-symbol="{{ $currency['symbol'] }}" data-precision="{{ $currency['precision'] }}">{{ $currency['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Display order
                        <input class="input" id="optOrder" type="number" min="0" step="1" placeholder="0">
                    </label>
                    <div class="field">
                        <span>Preview</span>
                        <span class="opt-preview" id="optRewardPreview">A follow pays the amount above.</span>
                    </div>
                </div>
                <p class="opt-hint">Rewards are credited to the user's bonus wallet. Amounts are stored in minor units, so a 3-decimal currency keeps its precision.</p>
            </section>

            <section class="opt-section">
                <h4>Availability</h4>
                <label class="opt-switch" id="optActiveToggle">
                    <span class="opt-switch-track"></span>
                    <span id="optActiveLabel">Live</span>
                    <input type="checkbox" id="optActive" hidden>
                </label>
                <p class="opt-hint">Paused platforms keep their history and reward records.</p>
            </section>
        </div>
        <footer class="opt-drawer-foot">
            <span class="opt-foot-note" id="optFootNote"></span>
            <button type="button" class="button secondary" data-opt-close>Cancel</button>
            <button type="button" class="button" id="optSave">Save platform</button>
        </footer>
    </aside>
</div>

<div class="opt-modal" id="optConfirm" hidden>
    <div class="opt-modal-backdrop" data-opt-cancel></div>
    <div class="opt-modal-card" role="dialog" aria-modal="true" aria-labelledby="optConfirmTitle">
        <h3 id="optConfirmTitle">Delete this platform?</h3>
        <p id="optConfirmCopy"></p>
        <p class="opt-errors" id="optConfirmError" hidden></p>
        <div class="opt-modal-foot">
            <button type="button" class="button secondary" data-opt-cancel>Cancel</button>
            <button type="button" class="button danger" id="optConfirmSubmit">Delete platform</button>
        </div>
    </div>
</div>

<div class="opt-toast" id="optToast" hidden role="status"></div>

<script>
    window.TL_SOCIAL = {
        editId: @json(request()->integer('edit') ?: null),
        endpoints: {
            data: @json(route('admin.social-platforms.data')),
            show: @json(route('admin.social-platforms.show', ['platform' => '__id__'])),
            store: @json(route('admin.social-platforms.store')),
            update: @json(route('admin.social-platforms.update', ['platform' => '__id__'])),
            toggle: @json(route('admin.social-platforms.toggle', ['platform' => '__id__'])),
            destroy: @json(route('admin.social-platforms.destroy', ['platform' => '__id__']))
        },
        statuses: { all: 'All', active: 'Live', paused: 'Paused' }
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/social-platforms.js') }}"></script>
@endpush
