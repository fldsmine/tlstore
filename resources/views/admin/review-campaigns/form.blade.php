@extends('admin.layout', ['title' => $campaign ? 'Edit review campaign' : 'New review campaign'])

@php
    $editing = $campaign !== null;
    $selectedApp = $selected['app'] ?? null;
    $selectedOwner = $selected['owner'] ?? null;
    $currentStatus = $defaults['status'] ?? 'draft';
    $statusChoices = $form['statuses'];
    if (! array_key_exists($currentStatus, $statusChoices)) {
        $statusChoices[$currentStatus] = str_replace('_', ' ', ucfirst($currentStatus));
    }
@endphp

@push('head')
@include('admin.partials.card-catalog-styles')
<style>
    .rf-shell{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:16px;align-items:start}
    @media(max-width:1100px){.rf-shell{grid-template-columns:1fr}}
    .rf-panel{border:1px solid var(--line);border-radius:14px;padding:14px 15px;background:#fff;margin-bottom:13px}
    .rf-panel h4{margin:0 0 10px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .rf-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .rf-grid .full{grid-column:1 / -1}
    .rf-field{display:flex;flex-direction:column;gap:5px;font-size:11px;font-weight:800;color:var(--muted)}
    .rf-field .input,.rf-field select,.rf-field input{font-size:12px}
    .rf-help{margin:0;font-size:10px;color:var(--muted);font-weight:600;line-height:1.5}
    .rf-picker{position:relative}
    .rf-picker-bar{display:flex;gap:7px}
    .rf-picker-bar .input{flex:1}
    .rf-results{border:1px solid var(--line);border-radius:11px;margin-top:7px;max-height:230px;overflow:auto;background:#fff}
    .rf-results[hidden]{display:none}
    .rf-result{display:flex;gap:9px;align-items:center;padding:8px 10px;border-bottom:1px solid #edf1ee;cursor:pointer}
    .rf-result:last-child{border-bottom:0}
    .rf-result:hover{background:#f6fbf8}
    .rf-result strong{display:block;font-size:11px;line-height:1.25}
    .rf-result small{display:block;font-size:9px;color:var(--muted);font-weight:600}
    .rf-result-icon{width:28px;height:28px;border-radius:9px;background:#eef6f1;color:var(--green);display:grid;place-items:center;font-size:11px;font-weight:900;flex:0 0 auto;overflow:hidden}
    .rf-result-icon img{width:100%;height:100%;object-fit:contain;background:#fff}
    .rf-result-note{font-size:10px;color:var(--muted);padding:8px 10px}
    .rf-selected{display:flex;gap:9px;align-items:center;border:1px solid #bfe3ce;background:#f3faf6;border-radius:11px;padding:8px 10px}
    .rf-selected strong{display:block;font-size:11px;line-height:1.25}
    .rf-selected small{display:block;font-size:9px;color:var(--muted);font-weight:600}
    .rf-selected button{margin-left:auto}
    .rf-selected[hidden]{display:none}
    .rf-money{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;margin-top:10px}
    .rf-money div{background:#f8fbf9;border:1px solid #eaf0ec;border-radius:11px;padding:8px 10px}
    .rf-money span{display:block;font-size:9px;letter-spacing:.7px;text-transform:uppercase;font-weight:900;color:#84968c}
    .rf-money strong{display:block;margin-top:1px;font-size:12px;font-weight:900;font-variant-numeric:tabular-nums}
    .rf-summary{position:sticky;top:86px}
    .rf-summary .rf-panel{margin-bottom:11px}
    .rf-kv{display:grid;grid-template-columns:104px minmax(0,1fr);gap:6px;font-size:11px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .rf-kv:last-child{border-bottom:0}
    .rf-kv span{color:var(--muted);font-weight:700;font-size:10px;text-transform:uppercase;letter-spacing:.6px;padding-top:1px}
    .rf-kv strong{font-weight:800;overflow-wrap:anywhere}
    .rf-check{display:flex;gap:8px;align-items:flex-start;font-size:10px;font-weight:700;color:var(--muted);padding:4px 0;line-height:1.45}
    .rf-check i{font-style:normal;width:15px;height:15px;border-radius:50%;background:#eef2ef;color:#8b9a92;display:grid;place-items:center;font-size:9px;font-weight:900;flex:0 0 auto;margin-top:1px}
    .rf-check.is-ok i{background:#e6f5ec;color:#08734f}
    .rf-check.is-bad i{background:#fdf3f2;color:#8a1f18}
    .rf-check.is-bad{color:#8a1f18}
    .rf-actions{display:flex;flex-direction:column;gap:8px}
    .rf-warning{margin:0 0 10px;font-size:11px;color:#8a1f18;background:#fdf3f2;border:1px solid #f0cfcc;border-radius:9px;padding:8px 10px}
    .rf-warning[hidden]{display:none}
    .rf-errors{margin:0 0 12px;font-size:11px;color:#8a1f18;background:#fdf3f2;border:1px solid #f0cfcc;border-radius:10px;padding:9px 11px}
    .rf-errors[hidden]{display:none}
    .rf-errors ul{margin:4px 0 0;padding-left:16px}
</style>
@endpush

@section('content')
<div class="opt-hero">
    <div>
        <div class="eyebrow">Marketplace · Reviews</div>
        <h2 class="page-title">{{ $editing ? 'Edit review campaign' : 'New review campaign' }}</h2>
        <p class="page-subtitle">
            {{ $editing
                ? 'Budget, reward and schedule for '.($campaign->app?->name ?? 'this listing').'. Currency and reward lock once reviewers have claimed slots.'
                : 'Pick an available app listing, attach a published questionnaire, and give the programme a budget. The campaign key is generated for you.' }}
        </p>
    </div>
    <div class="opt-hero-actions">
        <a class="button secondary" href="{{ route('admin.review-campaigns.index') }}">← All campaigns</a>
        @if($editing)
            <a class="button secondary" href="{{ route('admin.review-campaigns.report', ['campaign' => $campaign->id]) }}" target="_blank" rel="noopener">Open report</a>
        @endif
    </div>
</div>

<p class="rf-errors" id="rfErrors" hidden></p>

<div class="rf-shell">
    <div>
        <section class="rf-panel">
            <h4>App listing</h4>
            <div class="rf-field">
                <label for="rfAppSearch">Available app</label>
                <div class="rf-picker">
                    <div class="rf-picker-bar">
                        <input class="input" id="rfAppSearch" type="search" placeholder="Search the app catalog by name, developer, store or short code…" autocomplete="off" value="{{ $selectedApp['name'] ?? '' }}">
                        <button type="button" class="button secondary" id="rfAppSearchButton">Search</button>
                    </div>
                    <div class="rf-selected" id="rfAppSelected" @if(! $selectedApp) hidden @endif>
                        <span class="rf-result-icon" id="rfAppSelectedIcon">
                            @if(! empty($selectedApp['icon']))
                                <img src="{{ $selectedApp['icon'] }}" alt="">
                            @else
                                ▣
                            @endif
                        </span>
                        <span>
                            <strong id="rfAppSelectedName">{{ $selectedApp['name'] ?? '' }}</strong>
                            <small id="rfAppSelectedMeta">{{ trim(($selectedApp['developer'] ?? '').' · '.($selectedApp['store'] ?? ''), ' ·') }}</small>
                        </span>
                        <button type="button" class="button secondary small" id="rfAppClear">Change</button>
                    </div>
                    <div class="rf-results" id="rfAppResults" @if($selectedApp) hidden @endif>
                        <div class="rf-result-note">Available app listings{{ count($form['apps']) === 0 ? ': none are live yet' : ' — press Search to refine' }}.</div>
                        @foreach($form['apps'] as $app)
                            <div class="rf-result" data-app-id="{{ $app['id'] }}">
                                <span class="rf-result-icon">
                                    @if($app['icon'])
                                        <img src="{{ $app['icon'] }}" alt="">
                                    @else
                                        ▣
                                    @endif
                                </span>
                                <span>
                                    <strong>{{ $app['name'] }}</strong>
                                    <small>{{ trim($app['developer'].' · '.$app['store'], ' ·') }}</small>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
                <p class="rf-help">Only live app listings can run a campaign. Press <strong>Search</strong> to look up a different listing.</p>
            </div>
        </section>

        <section class="rf-panel">
            <h4>Owner</h4>
            <div class="rf-field">
                <label for="rfOwnerSearch">Registered user (optional)</label>
                <div class="rf-picker">
                    <div class="rf-picker-bar">
                        <input class="input" id="rfOwnerSearch" type="search" placeholder="Username, full name or email — then press Search" autocomplete="off">
                        <button type="button" class="button secondary" id="rfOwnerSearchButton">Search</button>
                    </div>
                    <div class="rf-selected" id="rfOwnerSelected" @if(! $selectedOwner) hidden @endif>
                        <span class="rf-result-icon">♙</span>
                        <span>
                            <strong id="rfOwnerSelectedName">{{ $selectedOwner['name'] ?? '' }}</strong>
                            <small id="rfOwnerSelectedMeta">{{ trim('@'.($selectedOwner['username'] ?? '').' · '.($selectedOwner['email'] ?? ''), ' ·@') }}</small>
                        </span>
                        <button type="button" class="button secondary small" id="rfOwnerClear">Remove</button>
                    </div>
                    <div class="rf-results" id="rfOwnerResults" hidden></div>
                </div>
                <p class="rf-help">Owners are only looked up when you search — nothing is queried while you type. Leave empty for a platform-owned campaign.</p>
            </div>
        </section>

        <section class="rf-panel">
            <h4>Questionnaire</h4>
            <div class="rf-grid">
                <label class="rf-field full" for="rfTemplateVersion">Published question version
                    <select class="input" id="rfTemplateVersion">
                        <option value="">Newest published version (default)</option>
                        @foreach($form['templates'] as $template)
                            <option value="{{ $template['id'] }}" @selected((string) ($defaults['review_template_version_id'] ?? '') === (string) $template['id'])>{{ $template['label'] }}</option>
                        @endforeach
                    </select>
                    <span class="rf-help">Only published versions can be answered. {{ count($form['templates']) }} published version(s) available.</span>
                </label>
            </div>
        </section>

        <section class="rf-panel">
            <h4>Budget &amp; reward</h4>
            <div class="rf-grid">
                <label class="rf-field" for="rfCurrency">Currency
                    <select class="input" id="rfCurrency">
                        @foreach($form['currencies'] as $currency)
                            <option value="{{ $currency['code'] }}"
                                    data-symbol="{{ $currency['symbol'] }}"
                                    data-precision="{{ $currency['precision'] }}"
                                    @selected(strtoupper($defaults['currency'] ?? 'USD') === $currency['code'])>{{ $currency['label'] }}</option>
                        @endforeach
                    </select>
                    <span class="rf-help">System-supported currencies, with their minor-unit precision.</span>
                </label>
                <label class="rf-field" for="rfMaximum">Maximum reviews
                    <input class="input" id="rfMaximum" type="number" min="1" step="1" value="{{ (int) ($defaults['maximum_review'] ?? 0) ?: '' }}" placeholder="e.g. 50">
                    <span class="rf-help">How many review slots the campaign sells.</span>
                </label>
                <label class="rf-field" for="rfBudget">Budget ({{ $defaults['currency'] ?? 'USD' }})
                    <input class="input" id="rfBudget" type="number" min="0" step="0.01" value="{{ $defaults['paid_amount'] ?? 0 }}">
                    <span class="rf-help">Major units. Stored as minor units on save.</span>
                </label>
                <label class="rf-field" for="rfReward">Reward per review ({{ $defaults['currency'] ?? 'USD' }})
                    <input class="input" id="rfReward" type="number" min="0" step="0.01" value="{{ $defaults['review_reward'] ?? 0 }}">
                    <span class="rf-help">Paid to the reviewer when the review is approved.</span>
                </label>
            </div>
            <div class="rf-money">
                <div><span>Needed for all slots</span><strong id="rfNeeded">—</strong></div>
                <div><span>Left after all slots</span><strong id="rfLeftover">—</strong></div>
                <div><span>Slots purchased</span><strong id="rfSlots">—</strong></div>
            </div>
        </section>

        <section class="rf-panel">
            <h4>Targeting &amp; schedule</h4>
            <div class="rf-grid">
                <label class="rf-field full" for="rfLocation">Location
                    <select class="input" id="rfLocation">
                        <option value="">Global — every supported country</option>
                        @php
                            $countryOptions = collect($form['locations'])->where('group', 'Countries');
                            $regionOptions = collect($form['locations'])->where('group', 'Regions');
                        @endphp
                        @if($countryOptions->isNotEmpty())
                            <optgroup label="Supported countries">
                                @foreach($countryOptions as $location)
                                    <option value="{{ $location['value'] }}" @selected((string) ($defaults['location'] ?? '') === (string) $location['value'])>{{ $location['label'] }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                        @if($regionOptions->isNotEmpty())
                            <optgroup label="Regions">
                                @foreach($regionOptions as $location)
                                    <option value="{{ $location['value'] }}" @selected((string) ($defaults['location'] ?? '') === (string) $location['value'])>{{ $location['label'] }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                    <span class="rf-help">Loaded from the supported countries and regions.</span>
                </label>
                <label class="rf-field" for="rfStartsAt">Starts at
                    <input class="input" id="rfStartsAt" type="datetime-local" value="{{ $defaults['starts_at'] ?? '' }}">
                </label>
                <label class="rf-field" for="rfEndsAt">Ends at
                    <input class="input" id="rfEndsAt" type="datetime-local" value="{{ $defaults['ends_at'] ?? '' }}">
                </label>
            </div>
        </section>

        <section class="rf-panel">
            <h4>Visibility</h4>
            <div class="rf-grid">
                <label class="rf-field" for="rfStatus">Status
                    <select class="input" id="rfStatus">
                        @foreach($statusChoices as $value => $label)
                            <option value="{{ $value }}" @selected($currentStatus === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="rf-help">Active campaigns appear in the app as soon as the schedule allows.</span>
                </label>
                <label class="rf-field" for="rfCampaignKey">Campaign key
                    <input class="input" id="rfCampaignKey" value="{{ $campaign->campaign_key ?? '' }}" placeholder="Generated on save" readonly>
                    <span class="rf-help">Used by the API and the audit log. It never changes.</span>
                </label>
            </div>
        </section>
    </div>

    <aside class="rf-summary">
        <section class="rf-panel">
            <h4>Summary</h4>
            <div class="rf-kv"><span>Listing</span><strong id="rfSummaryApp">{{ $selectedApp['name'] ?? 'Not selected' }}</strong></div>
            <div class="rf-kv"><span>Owner</span><strong id="rfSummaryOwner">{{ $selectedOwner['name'] ?? 'Platform' }}</strong></div>
            <div class="rf-kv"><span>Currency</span><strong id="rfSummaryCurrency">{{ strtoupper($defaults['currency'] ?? 'USD') }}</strong></div>
            <div class="rf-kv"><span>Budget</span><strong id="rfSummaryBudget">—</strong></div>
            <div class="rf-kv"><span>Reward</span><strong id="rfSummaryReward">—</strong></div>
            <div class="rf-kv"><span>Maximum</span><strong id="rfSummaryMaximum">—</strong></div>
            <div class="rf-kv"><span>Status</span><strong id="rfSummaryStatus">{{ $statusChoices[$currentStatus] ?? $currentStatus }}</strong></div>
        </section>

        <section class="rf-panel">
            <h4>Checks</h4>
            <div class="rf-check" id="rfCheckApp"><i>•</i><span>An available app listing is selected.</span></div>
            <div class="rf-check" id="rfCheckBudget"><i>•</i><span>The budget covers every slot.</span></div>
            <div class="rf-check" id="rfCheckReward"><i>•</i><span>The reward is greater than zero.</span></div>
            <div class="rf-check" id="rfCheckSchedule"><i>•</i><span>The end date comes after the start date.</span></div>
        </section>

        <p class="rf-warning" id="rfWarning" hidden></p>

        <div class="rf-actions">
            <button type="button" class="button" id="rfSubmit">{{ $editing ? 'Save changes' : 'Create campaign' }}</button>
            <a class="button secondary" href="{{ route('admin.review-campaigns.index') }}">Cancel</a>
        </div>
        <p class="rf-help" style="margin-top:9px">Saved over jQuery/AJAX. Campaign changes are written to the audit log.</p>
    </aside>
</div>

<script>
    window.TL_REVIEW_CAMPAIGN_FORM = {
        mode: @json($editing ? 'edit' : 'create'),
        campaignId: @json($editing ? (int) $campaign->id : null),
        selectedApp: @json($selectedApp),
        selectedOwner: @json($selectedOwner),
        initialTemplate: @json($defaults['review_template_version_id'] ?? null),
        limits: { claimed: @json($editing ? (int) $campaign->completed_reviews + (int) $campaign->reserved_reviews : 0), lockedCurrency: @json($editing ? strtoupper((string) $campaign->currency) : null), lockedReward: @json($editing ? (float) \App\Application\Money\CurrencyMinorUnits::fromMinor((int) $campaign->review_reward_minor, strtoupper((string) $campaign->currency)) : null) },
        endpoints: {
            apps: @json(route('admin.review-campaigns.lookup.apps')),
            owners: @json(route('admin.review-campaigns.lookup.owners')),
            store: @json(route('admin.review-campaigns.store')),
            update: @json(route('admin.review-campaigns.update', ['campaign' => '__id__']))
        }
    };
</script>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/review-campaign-form.js') }}"></script>
@endpush
