@extends('admin.layout', ['title' => 'Subscription groups'])

@push('head')
<style>
    .sg-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .sg-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .sg-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px;margin-bottom:14px}
    .sg-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .sg-search span{color:#7d9086;font-size:15px}
    .sg-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .sg-chips{display:flex;flex-wrap:wrap;gap:7px}
    .sg-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .sg-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .sg-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .sg-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .sg-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .sg-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .sg-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .sg-filters select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px;max-width:190px}
    .sg-filters select:focus{outline:0}
    .sg-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
    .sg-card{padding:0;overflow:hidden;display:flex;flex-direction:column}
    .sg-card-head{display:flex;align-items:flex-start;gap:12px;padding:15px 16px 12px;border-bottom:1px solid #edf1ee}
    .sg-mark{width:42px;height:42px;border-radius:13px;background:linear-gradient(135deg,#0d7a55,#3aa87c);color:#fff;display:grid;place-items:center;font-weight:900;font-size:13px;flex:0 0 auto;letter-spacing:.5px}
    .sg-card-head h3{margin:0;font-size:15px;letter-spacing:-.3px}
    .sg-card-head p{margin:3px 0 0;font-size:11px;color:var(--muted);overflow-wrap:anywhere}
    .sg-head-badges{margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:5px}
    .sg-facts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;padding:12px 16px;border-bottom:1px solid #edf1ee}
    .sg-fact span{display:block;font-size:9px;letter-spacing:.7px;text-transform:uppercase;font-weight:900;color:#84968c}
    .sg-fact strong{display:block;margin-top:2px;font-size:12px;font-weight:800;overflow-wrap:anywhere}
    .sg-plans{padding:6px 16px 12px;flex:1}
    .sg-plans h4{margin:8px 0 4px;font-size:9px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .sg-plan{display:flex;align-items:center;gap:9px;padding:7px 0;border-bottom:1px solid #f0f4f1;font-size:11.5px}
    .sg-plan:last-child{border-bottom:0}
    .sg-plan strong{font-weight:800;font-size:11.5px}
    .sg-plan .sg-plan-price{margin-left:auto;font-weight:900;font-variant-numeric:tabular-nums;white-space:nowrap}
    .sg-plan .sg-plan-interval{color:var(--muted);font-size:10px;font-weight:700;white-space:nowrap}
    .sg-plan.is-off{opacity:.55}
    .sg-plans-empty{padding:8px 0 4px;font-size:11px;color:var(--muted)}
    .sg-card-foot{display:flex;gap:7px;padding:11px 16px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .sg-empty{text-align:center;padding:48px 18px;color:var(--muted)}
    .sg-empty-icon{display:inline-grid;place-items:center;width:52px;height:52px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:21px;margin-bottom:10px}
    .sg-empty h3{margin:0;color:var(--ink);font-size:15px}
    .sg-empty p{margin:6px 0 0;font-size:12px}
    .sg-modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:18px}
    .sg-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.5);backdrop-filter:blur(3px)}
    .sg-modal-card{position:relative;width:min(520px,100%);background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(9,34,23,.3);display:flex;flex-direction:column;gap:12px;max-height:92vh;overflow:auto}
    .sg-modal-card h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .sg-modal-card p{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .sg-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .sg-form-grid .field.full{grid-column:1/-1}
    .sg-form-grid .field label{font-size:11px}
    .sg-color-field{display:flex;align-items:center;gap:10px}
    .sg-color-field input[type=color]{width:48px;height:40px;padding:3px;border:1px solid var(--line);border-radius:10px;background:#fff;cursor:pointer}
    .sg-color-value{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;text-transform:uppercase;max-width:150px}
    .sg-modal-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
    .sg-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:360px}
    .sg-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:1000px){.sg-grid{grid-template-columns:1fr}.sg-facts{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.sg-form-grid{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
<div class="sg-hero">
    <div>
        <div class="eyebrow">Packages & rewards</div>
        <h2 class="page-title">Subscription groups</h2>
        <p class="page-subtitle">The overview report for subscription packages: what each group contains, whether it is live, how many members it carries and what it earns each month.</p>
    </div>
    <div class="sg-hero-actions">
        <a class="button secondary" href="{{ route('admin.console.index', 'subscription-plans') }}">Subscription plans</a>
        <button type="button" class="button secondary" id="sgRefresh">↻ Refresh</button>
        <button type="button" class="button" id="sgNew">＋ New group</button>
    </div>
</div>

<div class="grid metric-grid" id="sgStats" aria-live="polite"></div>

<div class="card sg-toolbar">
    <label class="sg-search">
        <span aria-hidden="true">⌕</span>
        <input id="sgSearch" type="search" placeholder="Search group name, key or description…" autocomplete="off" aria-label="Search groups">
    </label>
    <div class="sg-chips" id="sgChips"></div>
    <div class="sg-filters">
        <label>Sort
            <select id="sgSort">
                <option value="order">Display order</option>
                <option value="name">Name A–Z</option>
                <option value="plans">Most plans</option>
                <option value="members">Most members</option>
            </select>
        </label>
        <button type="button" class="button secondary small" id="sgReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="sg-grid" id="sgGrid" aria-live="polite"></div>

<div class="card sg-empty" id="sgEmpty" hidden>
    <span class="sg-empty-icon">▤</span>
    <h3>No groups match these filters</h3>
    <p>Clear the search or create the first group for this catalog.</p>
</div>

<div class="sg-modal" id="sgForm" hidden>
    <div class="sg-modal-backdrop" data-sg-close></div>
    <div class="sg-modal-card" role="dialog" aria-modal="true" aria-labelledby="sgFormTitle">
        <h3 id="sgFormTitle">New group</h3>
        <p id="sgFormCopy">Groups label a band of plans in the mobile catalog. Plans keep pointing at their group when you rename it.</p>
        <form id="sgFormBody" class="sg-form-grid" novalidate>
            <div class="field">
                <label for="sgKey">Group key</label>
                <input class="input" id="sgKey" name="group_key" placeholder="starter" autocomplete="off" required>
                <span class="field-help">Lowercase letters, digits, dashes or underscores.</span>
            </div>
            <div class="field">
                <label for="sgName">Name</label>
                <input class="input" id="sgName" name="name" placeholder="Starter pack" autocomplete="off" required>
            </div>
            <div class="field full">
                <label for="sgDescription">Description</label>
                <textarea class="textarea" id="sgDescription" name="description" style="min-height:78px" placeholder="What this group is for…"></textarea>
            </div>
            <div class="field">
                <label for="sgColor">Group color tag</label>
                <div class="sg-color-field">
                    <input id="sgColor" type="color" value="#145A3D" aria-label="Choose group color">
                    <input class="input sg-color-value" id="sgColorValue" name="color_tag" value="145A3D" maxlength="7" pattern="#?[0-9A-Fa-f]{6}" required aria-label="Color hex value">
                </div>
            </div>
            <div class="field">
                <label for="sgSortOrder">Display order</label>
                <input class="input" id="sgSortOrder" name="sort_order" type="number" min="0" max="999" value="0">
            </div>
            <div class="field">
                <label for="sgActive">Visible in the catalog</label>
                <select class="select" id="sgActive" name="is_active">
                    <option value="1">Active</option>
                    <option value="0">Inactive</option>
                </select>
            </div>
        </form>
        <p class="errors" id="sgFormError" hidden></p>
        <div class="sg-modal-foot">
            <button type="button" class="button secondary" data-sg-close>Cancel</button>
            <button type="button" class="button" id="sgSave">Save group</button>
        </div>
    </div>
</div>

<div class="sg-modal" id="sgConfirm" hidden>
    <div class="sg-modal-backdrop" data-sg-cancel></div>
    <div class="sg-modal-card" role="dialog" aria-modal="true" aria-labelledby="sgConfirmTitle">
        <h3 id="sgConfirmTitle">Delete group?</h3>
        <p id="sgConfirmCopy"></p>
        <p class="errors" id="sgConfirmError" hidden></p>
        <div class="sg-modal-foot">
            <button type="button" class="button secondary" data-sg-cancel>Cancel</button>
            <button type="button" class="button danger" id="sgConfirmDelete">Delete</button>
        </div>
    </div>
</div>

<div class="sg-toast" id="sgToast" hidden role="status"></div>

<script>
    window.TL_GROUPS = {
        endpoints: {
            data: @json(route('admin.subscription-groups.data')),
            show: @json(route('admin.subscription-groups.show', ['group' => '__id__'])),
            store: @json(route('admin.subscription-groups.store')),
            update: @json(route('admin.subscription-groups.update', ['group' => '__id__'])),
            toggle: @json(route('admin.subscription-groups.toggle', ['group' => '__id__'])),
            destroy: @json(route('admin.subscription-groups.destroy', ['group' => '__id__']))
        },
        openId: @json(request('edit')),
        canDelete: true
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/subscription-groups.js') }}"></script>
@endpush
