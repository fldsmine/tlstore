@extends('admin.layout', ['title' => 'Admin accounts'])

@push('head')
@include('admin.partials.card-catalog-styles')
<style>
    .opt-avatar{font-size:15px;font-weight:900;color:var(--green);letter-spacing:.5px}
    .opt-self{font-size:9px;font-weight:900;letter-spacing:.6px;text-transform:uppercase;color:#8a5a08;background:#fdf6e7;border:1px solid #f0e0bd;border-radius:999px;padding:2px 7px}
    .opt-pass-row{display:flex;gap:7px;align-items:center}
    .opt-pass-row .input{flex:1}
</style>
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Workspace · Access</div>
        <h2 class="page-title">Admin accounts</h2>
        <p class="page-subtitle">Who can sign in to this console and what each role may reach. Password changes and deactivations revoke API tokens immediately.</p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.modules.index', 'audit-logs') }}">Audit log</a>
        <button type="button" class="button" id="optCreate">+ New admin</button>
    </div>
</div>

<div class="grid metric-grid" id="optStats" aria-live="polite"></div>

<div class="card opt-toolbar">
    <label class="opt-search">
        <span aria-hidden="true">⌕</span>
        <input id="optSearch" type="search" placeholder="Search name or email…" autocomplete="off">
    </label>
    <div class="opt-chips" id="optStatusChips"></div>
    <div class="opt-filters" id="optFilters">
        <label data-filter-wrap="role">Role
            <select id="optRole">
                <option value="">All roles</option>
                @foreach($roles as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label data-filter-wrap="sort">Sort
            <select id="optSort">
                <option value="newest">Newest first</option>
                <option value="name">Name A–Z</option>
                <option value="login">Recently signed in</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="optReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="opt-summary">
    <span class="badge" id="optCount">Loading…</span>
    <span class="muted" style="font-size:11px">Only super administrators can open this page. You cannot demote or delete yourself, or remove the last active super administrator.</span>
</div>

<div class="opt-grid" id="optCards"></div>

<div class="opt-empty card" id="optEmpty" hidden>
    <span class="opt-empty-icon">♙</span>
    <h3>No admin accounts match these filters</h3>
    <p>Clear the filters, or invite the first administrator.</p>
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
            <span class="opt-drawer-icon">♙</span>
            <div>
                <h3 id="optDrawerTitle">New administrator</h3>
                <p id="optDrawerSubtitle">Identity, role and console access</p>
            </div>
            <button type="button" class="opt-icon-button" data-opt-close aria-label="Close">✕</button>
        </header>
        <div class="opt-drawer-body">
            <p class="opt-errors" id="optFormError" hidden></p>

            <section class="opt-section">
                <h4>Identity</h4>
                <div class="opt-form">
                    <label class="field full">Full name
                        <input class="input" id="optName" maxlength="180" placeholder="e.g. Ada Nwosu">
                    </label>
                    <label class="field full">Email
                        <input class="input" id="optEmail" type="email" maxlength="191" placeholder="name@tlstore.test" autocomplete="off">
                    </label>
                    <label class="field full">Password
                        <div class="opt-pass-row">
                            <input class="input" id="optPassword" type="password" maxlength="255" placeholder="At least 14 characters" autocomplete="new-password">
                            <button type="button" class="button secondary small" id="optPasswordToggle" style="width:auto">Show</button>
                        </div>
                        <span class="opt-hint" id="optPasswordHint">Required. Minimum 14 characters — the account is created with it.</span>
                    </label>
                </div>
            </section>

            <section class="opt-section">
                <h4>Role</h4>
                <div class="opt-form">
                    <label class="field full">Role
                        <select class="input" id="optRoleField">
                            @foreach($roles as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <p class="opt-hint">Super administrators reach everything including this page; administrators reach everything except admin accounts; content, moderator and finance roles are limited to their own areas.</p>
            </section>

            <section class="opt-section">
                <h4>Access</h4>
                <label class="opt-switch" id="optActiveToggle">
                    <span class="opt-switch-track"></span>
                    <span id="optActiveLabel">Active</span>
                    <input type="checkbox" id="optActive" hidden>
                </label>
                <p class="opt-hint">Inactive accounts cannot sign in and their API tokens are revoked.</p>
            </section>
        </div>
        <footer class="opt-drawer-foot">
            <span class="opt-foot-note" id="optFootNote"></span>
            <button type="button" class="button secondary" data-opt-close>Cancel</button>
            <button type="button" class="button" id="optSave">Create account</button>
        </footer>
    </aside>
</div>

<div class="opt-modal" id="optConfirm" hidden>
    <div class="opt-modal-backdrop" data-opt-cancel></div>
    <div class="opt-modal-card" role="dialog" aria-modal="true" aria-labelledby="optConfirmTitle">
        <h3 id="optConfirmTitle">Delete this account?</h3>
        <p id="optConfirmCopy"></p>
        <p class="opt-errors" id="optConfirmError" hidden></p>
        <div class="opt-modal-foot">
            <button type="button" class="button secondary" data-opt-cancel>Cancel</button>
            <button type="button" class="button danger" id="optConfirmSubmit">Delete account</button>
        </div>
    </div>
</div>

<div class="opt-toast" id="optToast" hidden role="status"></div>

<script>
    window.TL_ADMINS = {
        editId: @json(request()->integer('edit') ?: null),
        roles: @json($roles),
        endpoints: {
            data: @json(route('admin.admins.data')),
            show: @json(route('admin.admins.show', ['account' => '__id__'])),
            store: @json(route('admin.admins.store')),
            update: @json(route('admin.admins.update', ['account' => '__id__'])),
            toggle: @json(route('admin.admins.toggle', ['account' => '__id__'])),
            destroy: @json(route('admin.admins.destroy', ['account' => '__id__']))
        },
        statuses: { all: 'All', active: 'Active', inactive: 'Inactive' }
    };
</script>
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/admin-accounts.js') }}"></script>
@endpush
