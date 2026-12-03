@extends('admin.layout', ['title' => 'Withdrawal methods'])

@push('head')
@include('admin.partials.card-catalog-styles')
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Finance · Payouts</div>
        <h2 class="page-title">Withdrawal methods</h2>
        <p class="page-subtitle">How users can take money out, the payout details each method asks for and the service fee kept from every payout.</p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.withdrawals.index') }}">Withdrawals workspace</a>
        <button type="button" class="button" id="optCreate">+ New withdrawal method</button>
    </div>
</div>

<div class="grid metric-grid" id="optStats" aria-live="polite"></div>

<div class="card opt-toolbar">
    <label class="opt-search">
        <span aria-hidden="true">⌕</span>
        <input id="optSearch" type="search" placeholder="Search name, key, currency or a payout field…" autocomplete="off">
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
                <option value="fee">Highest fee</option>
                <option value="fee_low">Lowest fee</option>
                <option value="newest">Newest first</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="optReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="opt-summary">
    <span class="badge" id="optCount">Loading…</span>
    <span class="muted" style="font-size:11px">The fee is taken from the requested amount; the payout is what the user receives.</span>
</div>

<div class="opt-grid" id="optCards"></div>

<div class="opt-empty card" id="optEmpty" hidden>
    <span class="opt-empty-icon">⇧</span>
    <h3>No withdrawal methods match these filters</h3>
    <p>Clear the filters, or add the first method users can withdraw to.</p>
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
            <span class="opt-drawer-icon">⇧</span>
            <div>
                <h3 id="optDrawerTitle">New withdrawal method</h3>
                <p id="optDrawerSubtitle">Payout route, fee and the details it asks users for</p>
            </div>
            <button type="button" class="opt-icon-button" data-opt-close aria-label="Close">✕</button>
        </header>
        <div class="opt-drawer-body">
            <p class="opt-errors" id="optFormError" hidden></p>

            <section class="opt-section">
                <h4>Identity</h4>
                <div class="opt-form">
                    <label class="field full">Display name
                        <input class="input" id="optName" maxlength="191" placeholder="e.g. Bank Transfer">
                    </label>
                    <label class="field">Method key
                        <input class="input" id="optKey" maxlength="191" placeholder="e.g. bank_transfer" autocomplete="off">
                        <span class="opt-hint">Unique. <code>bank_transfer</code>, <code>mobile_money</code>, <code>paypal</code> and <code>crypto</code> drive the app's payout forms.</span>
                    </label>
                    <label class="field">Icon
                        <input class="input" id="optIcon" maxlength="191" placeholder="🏦">
                    </label>
                    <label class="field">Currency
                        <input class="input" id="optNewCurrency" maxlength="10" placeholder="USD" autocomplete="off">
                    </label>
                    <label class="field">Display order
                        <input class="input" id="optOrder" type="number" min="0" step="1" placeholder="1">
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Fee &amp; limits</h4>
                <div class="opt-form">
                    <label class="field">Service fee (%)
                        <input class="input" id="optTax" type="number" min="0" max="100" step="0.01" placeholder="10">
                        <span class="opt-hint">Kept by the platform when a withdrawal is paid or rejected.</span>
                    </label>
                    <label class="field">Minimum withdrawal
                        <input class="input" id="optMin" type="number" min="0" step="0.01" placeholder="16">
                    </label>
                </div>
                <p class="opt-preview" id="optFeePreview">A 100.00 withdrawal pays out 90.00 after a 10% fee.</p>
            </section>

            <section class="opt-section">
                <h4>Payout details asked from the user</h4>
                <div class="opt-tags" id="optFieldPicker"></div>
                <div class="opt-builder-row" style="margin-top:10px">
                    <input class="input" id="optCustomField" maxlength="80" placeholder="Custom field key, e.g. sort_code">
                    <button type="button" class="button secondary small" id="optAddField" style="width:auto">Add</button>
                </div>
                <div class="opt-selected" id="optFieldSelected"></div>
                <p class="opt-hint">Selected fields become the payout form the user fills in, in this order. At least one is required.</p>
            </section>

            <section class="opt-section">
                <h4>Presentation</h4>
                <div class="opt-form">
                    <label class="field full">Description
                        <textarea class="textarea" id="optDescription" style="min-height:70px" placeholder="Transfer to your bank account"></textarea>
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Availability</h4>
                <label class="opt-switch" id="optActiveToggle">
                    <span class="opt-switch-track"></span>
                    <span id="optActiveLabel">Available to users</span>
                    <input type="checkbox" id="optActive" hidden>
                </label>
                <p class="opt-hint">Paused methods keep their history but cannot be chosen for new withdrawals.</p>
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
        kind: 'withdrawal',
        editId: @json(request()->integer('edit') ?: null),
        knownFields: @json($known_fields),
        endpoints: {
            data: @json(route('admin.withdrawal-options.data')),
            show: @json(route('admin.withdrawal-options.show', ['option' => '__id__'])),
            store: @json(route('admin.withdrawal-options.store')),
            update: @json(route('admin.withdrawal-options.update', ['option' => '__id__'])),
            toggle: @json(route('admin.withdrawal-options.toggle', ['option' => '__id__'])),
            destroy: @json(route('admin.withdrawal-options.destroy', ['option' => '__id__']))
        },
        statuses: { all: 'All', available: 'Available', paused: 'Paused' }
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/options.js') }}"></script>
@endpush
