@extends('admin.layout', ['title' => 'Deposit methods'])

@push('head')
@include('admin.partials.card-catalog-styles')
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Finance · Manual deposits</div>
        <h2 class="page-title">Deposit methods</h2>
        <p class="page-subtitle">The accounts users can pay into when a gateway is unavailable. Each method lists the accounts shown on the funding screen, the exchange rate and the charge added on top.</p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.modules.index', 'deposit-moderation') }}">Deposit approvals</a>
        <button type="button" class="button" id="optCreate">+ New deposit method</button>
    </div>
</div>

<div class="grid metric-grid" id="optStats" aria-live="polite"></div>

<div class="card opt-toolbar">
    <label class="opt-search">
        <span aria-hidden="true">⌕</span>
        <input id="optSearch" type="search" placeholder="Search name, key, currency or an account…" autocomplete="off">
    </label>
    <div class="opt-chips" id="optStatusChips"></div>
    <div class="opt-filters" id="optFilters">
        <label data-filter-wrap="currency">Currency
            <select id="optCurrency">
                <option value="">All currencies</option>
                @foreach($currencies as $currency)
                    <option value="{{ $currency }}">{{ $currency }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="sort">Sort
            <select id="optSort">
                <option value="order">Display order</option>
                <option value="name">Name A–Z</option>
                <option value="newest">Newest first</option>
                <option value="oldest">Oldest first</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="optReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="opt-summary">
    <span class="badge" id="optCount">Loading…</span>
    <span class="muted" style="font-size:11px">Changes reach the funding screen immediately — nothing is cached.</span>
</div>

<div class="opt-grid" id="optCards"></div>

<div class="opt-empty card" id="optEmpty" hidden>
    <span class="opt-empty-icon">⇩</span>
    <h3>No deposit methods match these filters</h3>
    <p>Clear the filters, or add the first method users can pay into.</p>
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
            <span class="opt-drawer-icon">⇩</span>
            <div>
                <h3 id="optDrawerTitle">New deposit method</h3>
                <p id="optDrawerSubtitle">Manual transfers users make outside a gateway</p>
            </div>
            <button type="button" class="opt-icon-button" data-opt-close aria-label="Close">✕</button>
        </header>
        <div class="opt-drawer-body">
            <p class="opt-errors" id="optFormError" hidden></p>

            <section class="opt-section">
                <h4>Identity</h4>
                <div class="opt-form">
                    <label class="field full">Display name
                        <input class="input" id="optName" maxlength="191" placeholder="e.g. NAIRA">
                    </label>
                    <label class="field">Method key
                        <input class="input" id="optKey" maxlength="191" placeholder="e.g. naira" autocomplete="off">
                        <span class="opt-hint">Unique, letters/dashes/underscores. The app uses it to identify the option.</span>
                    </label>
                    <label class="field">Method code
                        <input class="input" id="optCode" type="number" min="0" step="1" placeholder="1003">
                    </label>
                    <label class="field">Currency
                        <input class="input" id="optNewCurrency" maxlength="10" placeholder="NGN" autocomplete="off">
                    </label>
                    <label class="field">Symbol
                        <input class="input" id="optSymbol" maxlength="10" placeholder="₦">
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Rate &amp; charges</h4>
                <div class="opt-form">
                    <label class="field">Exchange rate (1 USD =)
                        <input class="input" id="optRate" type="number" min="0" step="0.0001" placeholder="1500">
                    </label>
                    <label class="field">Display order
                        <input class="input" id="optOrder" type="number" min="0" step="1" placeholder="1">
                    </label>
                    <label class="field">Percent charge (%)
                        <input class="input" id="optPercent" type="number" min="0" max="100" step="0.01" placeholder="0">
                    </label>
                    <label class="field">Fixed charge
                        <input class="input" id="optFixed" type="number" min="0" step="0.01" placeholder="0">
                    </label>
                </div>
                <p class="opt-preview" id="optChargePreview">A USD 100.00 deposit is charged on top of the converted amount.</p>
            </section>

            <section class="opt-section">
                <h4>Deposit accounts</h4>
                <div class="opt-builder" id="optAccounts"></div>
                <button type="button" class="button secondary small" id="optAddAccount" style="margin-top:9px">+ Add account</button>
                <p class="opt-hint">One account per row — e.g. <code>0508466528 - ODEI ROSE BIANTEY - VODAFONE</code> or a wallet address. These lines are shown to the user exactly as written.</p>
            </section>

            <section class="opt-section">
                <h4>Presentation</h4>
                <div class="opt-form">
                    <label class="field full">Description
                        <textarea class="textarea" id="optDescription" style="min-height:74px" placeholder="Kindly pay to the account below and submit your proof"></textarea>
                    </label>
                    <label class="field full">Logo path or URL
                        <input class="input" id="optLogo" maxlength="2048" placeholder="payment/bank.png">
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Availability</h4>
                <label class="opt-switch" id="optActiveToggle">
                    <span class="opt-switch-track"></span>
                    <span id="optActiveLabel">Accepting deposits</span>
                    <input type="checkbox" id="optActive" hidden>
                </label>
                <p class="opt-hint">Paused methods stay configured but disappear from the funding screen.</p>
            </section>
        </div>
        <footer class="opt-drawer-foot">
            <span class="opt-foot-note" id="optFootNote"></span>
            <button type="button" class="button secondary" data-opt-close>Cancel</button>
            <button type="button" class="button" id="optSave">Save method</button>
        </footer>
    </aside>
</div>

<div class="opt-modal" id="optConfirm" hidden>
    <div class="opt-modal-backdrop" data-opt-cancel></div>
    <div class="opt-modal-card" role="dialog" aria-modal="true" aria-labelledby="optConfirmTitle">
        <h3 id="optConfirmTitle">Delete this method?</h3>
        <p id="optConfirmCopy"></p>
        <p class="opt-errors" id="optConfirmError" hidden></p>
        <div class="opt-modal-foot">
            <button type="button" class="button secondary" data-opt-cancel>Cancel</button>
            <button type="button" class="button danger" id="optConfirmSubmit">Delete method</button>
        </div>
    </div>
</div>

<div class="opt-toast" id="optToast" hidden role="status"></div>

<script>
    window.TL_OPTIONS = {
        kind: 'payment',
        editId: @json(request()->integer('edit') ?: null),
        endpoints: {
            data: @json(route('admin.payment-options.data')),
            show: @json(route('admin.payment-options.show', ['option' => '__id__'])),
            store: @json(route('admin.payment-options.store')),
            update: @json(route('admin.payment-options.update', ['option' => '__id__'])),
            toggle: @json(route('admin.payment-options.toggle', ['option' => '__id__'])),
            destroy: @json(route('admin.payment-options.destroy', ['option' => '__id__']))
        },
        statuses: { all: 'All', active: 'Accepting deposits', paused: 'Paused' }
    };
</script>
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/options.js') }}"></script>
@endpush
