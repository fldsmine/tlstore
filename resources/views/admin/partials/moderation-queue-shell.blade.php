<div class="mq-hero">
    <div>
        <div class="eyebrow">{{ $queue['eyebrow'] }}</div>
        <h2 class="page-title">{{ $queue['heading'] }}</h2>
        <p class="page-subtitle">{{ $queue['subtitle'] }}</p>
    </div>
    <div class="mq-hero-actions">
        @foreach($heroLinks ?? [] as $link)
            <a class="button secondary" href="{{ $link['url'] }}">{{ $link['label'] }}</a>
        @endforeach
        <button type="button" class="button secondary" id="mqRefresh">↻ Refresh</button>
    </div>
</div>

<div class="grid metric-grid" id="mqStats" aria-live="polite"></div>

<div class="card mq-toolbar">
    <label class="mq-search">
        <span aria-hidden="true">⌕</span>
        <input id="mqSearch" type="search" placeholder="{{ $queue['search_placeholder'] }}" autocomplete="off" aria-label="{{ $queue['search_placeholder'] }}">
    </label>
    <div class="mq-chips" id="mqStatusChips"></div>
    <div class="mq-filters" id="mqFilters">
        @foreach($queue['filter_selects'] as $select)
            <label data-filter-wrap="{{ $select['key'] }}">
                {{ $select['label'] }}
                <select data-mq-filter="{{ $select['key'] }}" id="mqFilter-{{ $select['key'] }}">
                    @foreach($select['options'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <label data-filter-wrap="sort">
            Sort
            <select data-mq-filter="sort" id="mqFilter-sort">
                @foreach($queue['sorts'] as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button type="button" class="button secondary small" id="mqReset" hidden>✕ Clear filters</button>
    </div>
</div>

<div class="mq-summary">
    <span class="badge" id="mqCount">Loading…</span>
    <label>Show
        <select id="mqPerPage">
            <option value="12">12</option>
            <option value="24">24</option>
            <option value="48">48</option>
        </select>
    </label>
</div>

<div class="card mq-list" id="mqList" aria-live="polite"></div>

<div class="mq-empty" id="mqEmpty" hidden>
    <span class="mq-empty-icon">{{ $queue['icon'] }}</span>
    <h3>{{ $queue['empty_title'] }}</h3>
    <p>{{ $queue['empty_copy'] }}</p>
</div>

<div class="pagination" id="mqPager" hidden>
    <span id="mqRange"></span>
    <div style="display:flex;align-items:center;gap:8px">
        <button type="button" class="button secondary small" data-mq-page="prev">← Previous</button>
        <span class="badge" id="mqPageLabel"></span>
        <button type="button" class="button secondary small" data-mq-page="next">Next →</button>
    </div>
</div>

<div class="mq-drawer" id="mqDrawer" hidden>
    <div class="mq-drawer-backdrop" data-mq-close></div>
    <aside class="mq-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="mqDrawerTitle">
        <header class="mq-drawer-head">
            <span class="mq-drawer-icon" id="mqDrawerIcon">{{ $queue['icon'] }}</span>
            <div>
                <h3 id="mqDrawerTitle">{{ $queue['heading'] }}</h3>
                <p id="mqDrawerSubtitle"></p>
            </div>
            <span class="badge" id="mqDrawerBadge" hidden></span>
            <button type="button" class="mq-icon-button" data-mq-close aria-label="Close">✕</button>
        </header>
        <div class="mq-drawer-body" id="mqDrawerBody"></div>
        <footer class="mq-drawer-foot">
            <span class="mq-foot-note" id="mqFootNote"></span>
            <button type="button" class="button danger" id="mqReject" hidden>{{ $queue['reject_label'] }}</button>
            <button type="button" class="button" id="mqApprove" hidden>{{ $queue['approve_label'] }}</button>
            <a class="button secondary" id="mqProof" hidden target="_blank" rel="noopener">Open proof</a>
            <button type="button" class="button secondary" data-mq-close>Close</button>
        </footer>
    </aside>
</div>

<div class="mq-modal" id="mqConfirm" hidden>
    <div class="mq-modal-backdrop" data-mq-cancel></div>
    <div class="mq-modal-card" role="dialog" aria-modal="true" aria-labelledby="mqConfirmTitle">
        <h3 id="mqConfirmTitle"></h3>
        <p id="mqConfirmCopy"></p>
        <div class="field" id="mqReasonCodeField" hidden>
            <label for="mqReasonCode">Reason code</label>
            <select id="mqReasonCode"></select>
        </div>
        <div class="field">
            <label for="mqReasonText" id="mqReasonLabel">Note</label>
            <textarea class="textarea" id="mqReasonText" style="min-height:92px" placeholder="Optional note for the record. Required when rejecting."></textarea>
            <span class="field-help" id="mqReasonHelp">The user is notified in the app for every decision.</span>
        </div>
        <p class="errors" id="mqConfirmError" hidden></p>
        <div class="mq-modal-foot">
            <button type="button" class="button secondary" data-mq-cancel>Cancel</button>
            <button type="button" class="button" id="mqConfirmSubmit">Confirm</button>
        </div>
    </div>
</div>

<div class="mq-toast" id="mqToast" hidden role="status"></div>

<script>
    window.TL_MOD_QUEUE = @json($queue);
</script>
