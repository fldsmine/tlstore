@php
    $statusTone = $campaign->status?->value === 'active' ? 'green' : (in_array($campaign->status?->value, ['rejected', 'ended'], true) ? 'red' : 'gold');
    $app = $campaign->app;
@endphp

<style>
    .rcr-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:14px}
    .rcr-hero h4{margin:0;font-size:15px;letter-spacing:-.2px}
    .rcr-hero p{margin:4px 0 0;font-size:11px;color:var(--muted)}
    .rcr-tags{display:flex;flex-wrap:wrap;gap:6px;margin-top:7px}
    .rcr-tag{font-size:10px;font-weight:800;background:#f1f5f2;border:1px solid #e3eae5;border-radius:999px;padding:2px 8px;color:#3d564a}
    .rcr-money{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:9px;margin-bottom:14px}
    .rcr-money div{background:#f8fbf9;border:1px solid #eaf0ec;border-radius:12px;padding:10px 11px}
    .rcr-money span{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;font-weight:900;color:#84968c}
    .rcr-money strong{display:block;margin-top:2px;font-size:15px;font-weight:900;letter-spacing:-.3px;font-variant-numeric:tabular-nums}
    .rcr-money small{display:block;margin-top:1px;font-size:10px;color:var(--muted);font-weight:700}
    .rcr-grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:12px;margin-bottom:14px}
    .rcr-panel{border:1px solid var(--line);border-radius:13px;padding:12px 13px}
    .rcr-panel h5{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .rcr-bars{display:flex;flex-direction:column;gap:7px}
    .rcr-bar{display:grid;grid-template-columns:86px minmax(0,1fr) 42px;align-items:center;gap:8px;font-size:11px;font-weight:700}
    .rcr-bar em{font-style:normal;color:var(--muted);font-size:10px;text-align:right;font-variant-numeric:tabular-nums}
    .rcr-bar-track{height:8px;border-radius:999px;background:#eef2ef;overflow:hidden}
    .rcr-bar-track span{display:block;height:100%;border-radius:999px;background:#39a97a}
    .rcr-bar.is-gold .rcr-bar-track span{background:#e5ae2e}
    .rcr-bar.is-red .rcr-bar-track span{background:#c25048}
    .rcr-kv{display:grid;grid-template-columns:110px minmax(0,1fr);gap:6px;font-size:11px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .rcr-kv:last-child{border-bottom:0}
    .rcr-kv span{color:var(--muted);font-weight:700;font-size:10px;text-transform:uppercase;letter-spacing:.6px;padding-top:2px}
    .rcr-kv strong{font-weight:700;overflow-wrap:anywhere}
    .rcr-table-wrap{border:1px solid var(--line);border-radius:12px;overflow:auto}
    .rcr-table{width:100%;border-collapse:collapse;min-width:640px;font-size:11px}
    .rcr-table th{font-size:9px;letter-spacing:.7px;text-transform:uppercase;color:#75867d;background:#f7faf7;text-align:left;padding:8px 9px;white-space:nowrap}
    .rcr-table td{padding:8px 9px;border-top:1px solid #edf1ee;vertical-align:middle}
    .rcr-table tbody tr{cursor:pointer;transition:background .12s}
    .rcr-table tbody tr:hover{background:#f6fbf8}
    .rcr-reviewer{display:flex;align-items:center;gap:7px}
    .rcr-avatar{width:26px;height:26px;border-radius:9px;background:#eef6f1;color:var(--green);display:grid;place-items:center;font-size:10px;font-weight:900;flex:0 0 auto}
    .rcr-reviewer strong{display:block;font-size:11px;line-height:1.2}
    .rcr-reviewer small{display:block;color:var(--muted);font-size:9px;font-weight:600}
    .rcr-empty{padding:26px 12px;text-align:center;color:var(--muted);font-size:11px}
    .rcr-flags{display:flex;gap:4px;flex-wrap:wrap}
    .rcr-flag{font-size:9px;font-weight:900;border-radius:999px;padding:1px 6px;background:#fdf3f2;color:#8a1f18;border:1px solid #f0cfcc}
    .rcr-foot{margin-top:10px;font-size:10px;color:var(--muted)}
    @media(max-width:900px){.rcr-money{grid-template-columns:repeat(2,minmax(0,1fr))}.rcr-grid{grid-template-columns:1fr}}
</style>

<div class="rcr-hero">
    <div>
        <h4>{{ $app?->name ?? 'Removed app' }}</h4>
        <p>{{ $app?->developer ?: 'Independent listing' }} · {{ $app?->store ?: 'Store unknown' }} @if($app?->category) · {{ $app->category }} @endif</p>
        <div class="rcr-tags">
            <span class="badge {{ $statusTone === 'green' ? 'green' : ($statusTone === 'red' ? 'red' : 'gold') }}">{{ str($campaign->status?->value ?? 'draft')->replace('_', ' ')->title() }}</span>
            <span class="rcr-tag">{{ $campaign->campaign_key }}</span>
            <span class="rcr-tag">{{ $campaign->location ?? 'Global' }}</span>
            <span class="rcr-tag">{{ $campaign->currency }}</span>
        </div>
    </div>
    <div style="text-align:right;font-size:10px;color:var(--muted);font-weight:700;line-height:1.6">
        @if($campaign->starts_at)Starts {{ $campaign->starts_at->format('d M Y H:i') }}@endif<br>
        @if($campaign->ends_at)Ends {{ $campaign->ends_at->format('d M Y H:i') }}@endif<br>
        @if(! $campaign->starts_at && ! $campaign->ends_at)Runs until paused<br>@endif
        Updated {{ $campaign->updated_at?->diffForHumans() }}
    </div>
</div>

<div class="rcr-money">
    <div><span>Budget</span><strong>{{ $report['budget'] }} {{ $report['currency'] }}</strong><small>{{ $report['budget_minor'] }} minor units</small></div>
    <div><span>Reward / review</span><strong>{{ $report['reward'] }} {{ $report['currency'] }}</strong><small>Paid on approval</small></div>
    <div><span>Paid out</span><strong>{{ $report['spent'] }} {{ $report['currency'] }}</strong><small>{{ $report['completed'] }} approved review(s)</small></div>
    <div><span>Remaining</span><strong>{{ $report['remaining'] }} {{ $report['currency'] }}</strong><small>{{ $report['reserved'] }} reserved in open slots</small></div>
</div>

<div class="rcr-grid">
    <section class="rcr-panel">
        <h5>Slots</h5>
        <div class="rcr-bars">
            @php
                $maximum = $report['maximum'];
                $claimedBar = $maximum && $maximum > 0 ? min(100, (int) round(($report['claimed'] / $maximum) * 100)) : 0;
                $submitted = $report['submissions']['total'];
                $approved = $report['submissions']['approved'];
                $rejected = $report['submissions']['rejected'];
                $pending = $report['submissions']['pending'];
                $submittedBase = max(1, $submitted);
            @endphp
            <div class="rcr-bar">
                <span>Claimed</span>
                <div class="rcr-bar-track"><span style="width:{{ $claimedBar }}%"></span></div>
                <em>{{ $report['claimed'] }}{{ $maximum ? ' / '.$maximum : '' }}</em>
            </div>
            <div class="rcr-bar is-gold">
                <span>In progress</span>
                <div class="rcr-bar-track"><span style="width:{{ $maximum && $maximum > 0 ? min(100, (int) round(($report['reserved_reviews'] / $maximum) * 100)) : 0 }}%"></span></div>
                <em>{{ $report['reserved_reviews'] }}</em>
            </div>
            <div class="rcr-bar">
                <span>Approved</span>
                <div class="rcr-bar-track"><span style="width:{{ (int) round(($approved / $submittedBase) * 100) }}%"></span></div>
                <em>{{ $approved }}</em>
            </div>
            <div class="rcr-bar is-red">
                <span>Rejected</span>
                <div class="rcr-bar-track"><span style="width:{{ (int) round(($rejected / $submittedBase) * 100) }}%"></span></div>
                <em>{{ $rejected }}</em>
            </div>
            <div class="rcr-bar is-gold">
                <span>Awaiting</span>
                <div class="rcr-bar-track"><span style="width:{{ (int) round(($pending / $submittedBase) * 100) }}%"></span></div>
                <em>{{ $pending }}</em>
            </div>
        </div>
        <p class="rcr-foot">
            {{ $report['slots_left'] === null ? 'Unlimited slots.' : $report['slots_left'].' slot(s) left.' }}
            {{ $report['attention_flags'] }} review(s) carried risk signals.
        </p>
    </section>

    <section class="rcr-panel">
        <h5>Quality</h5>
        <div class="rcr-kv"><span>Approval rate</span><strong>{{ $report['approval_rate'] === null ? 'Not decided yet' : $report['approval_rate'].'%' }}</strong></div>
        <div class="rcr-kv"><span>Average time</span><strong>{{ $report['avg_duration'] === null ? '—' : intdiv($report['avg_duration'], 60).'m '.($report['avg_duration'] % 60).'s' }}</strong></div>
        <div class="rcr-kv"><span>Questionnaire</span><strong>{{ $campaign->reviewTemplateVersion?->template?->name ?? 'Newest published' }}{{ $campaign->reviewTemplateVersion ? ' · v'.$campaign->reviewTemplateVersion->version : '' }}</strong></div>
        <div class="rcr-kv"><span>Owner</span><strong>{{ $campaign->owner?->full_name ?: ($campaign->owner?->username ?: 'Unassigned') }}</strong></div>
        <div class="rcr-kv"><span>App reports</span><strong>{{ $campaign->reports()->count() }} filed on this campaign</strong></div>
    </section>
</div>

<section class="rcr-panel">
    <h5>Reviews ({{ $report['submissions']['total'] }}{{ $truncated ? ', latest '.count($reviews) : '' }})</h5>
    @if(count($reviews) === 0)
        <p class="rcr-empty">No reviewer has submitted an answer for this campaign yet.</p>
    @else
        <div class="rcr-table-wrap">
            <table class="rcr-table">
                <thead>
                <tr>
                    <th>Reviewer</th>
                    <th>Status</th>
                    <th>Submitted</th>
                    <th>Time</th>
                    <th>Reward</th>
                    <th>Signals</th>
                    <th></th>
                </tr>
                </thead>
                <tbody id="rcReportReviews">
                @foreach($reviews as $review)
                    <tr data-rc-review="{{ $review['id'] }}" title="Open this review's report">
                        <td>
                            <div class="rcr-reviewer">
                                <span class="rcr-avatar">{{ $review['initials'] }}</span>
                                <span>
                                    <strong>{{ $review['reviewer'] }}</strong>
                                    <small>{{ '@'.$review['username'] }}</small>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="badge {{ $review['status_tone'] === 'green' ? 'green' : ($review['status_tone'] === 'red' ? 'red' : 'gold') }}">{{ $review['status_label'] }}</span>
                            @if($review['decision'] && $review['decision']['reason_code'])
                                <div class="muted" style="font-size:9px;margin-top:2px">{{ $review['decision']['reason_code'] }}</div>
                            @endif
                        </td>
                        <td>{{ $review['submitted_at'] ?? '—' }}</td>
                        <td>{{ $review['duration'] }}</td>
                        <td>{{ $review['reward'] }} {{ $review['reward_currency'] }}</td>
                        <td>
                            @if($review['risk_signals'] > 0)
                                <div class="rcr-flags"><span class="rcr-flag">{{ $review['risk_signals'] }}</span></div>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td style="text-align:right"><span class="button secondary small">Report</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if($truncated)
            <p class="rcr-foot">Showing the {{ count($reviews) }} most recent reviews. Use the review queue to search older submissions.</p>
        @endif
    @endif
</section>
