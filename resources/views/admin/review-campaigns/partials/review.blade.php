@php
    $statusTone = $review['status_tone'] === 'green' ? 'green' : ($review['status_tone'] === 'red' ? 'red' : 'gold');
    $attentionTotal = 0;
    $attentionFailed = 0;
    $riskTotal = 0;
    foreach ($steps as $step) {
        foreach ($step['answers'] as $answer) {
            if ($answer['attention'] !== null) {
                $attentionTotal++;
                if (! $answer['attention']['passed']) {
                    $attentionFailed++;
                }
            }
            if ($answer['risk']) {
                $riskTotal++;
            }
        }
    }
@endphp

<style>
    .rv-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:13px}
    .rv-hero h4{margin:0;font-size:14px;letter-spacing:-.2px}
    .rv-hero p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .rv-facts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin-bottom:13px}
    .rv-facts div{background:#f8fbf9;border:1px solid #eaf0ec;border-radius:11px;padding:8px 10px}
    .rv-facts span{display:block;font-size:9px;letter-spacing:.7px;text-transform:uppercase;font-weight:900;color:#84968c}
    .rv-facts strong{display:block;margin-top:2px;font-size:12px;font-weight:800}
    .rv-panel{border:1px solid var(--line);border-radius:13px;padding:12px 13px;margin-bottom:11px}
    .rv-panel h5{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .rv-step{margin-bottom:12px}
    .rv-step:last-child{margin-bottom:0}
    .rv-step-name{font-size:10px;font-weight:900;letter-spacing:.8px;text-transform:uppercase;color:#6b8076;margin:0 0 6px}
    .rv-q{border:1px solid #eaf0ec;border-radius:11px;padding:9px 11px;margin-bottom:7px;background:#fff}
    .rv-q.has-risk{border-color:#f0cfcc;background:#fffbfa}
    .rv-q-prompt{margin:0;font-size:11px;font-weight:800;line-height:1.45}
    .rv-q-hint{margin:2px 0 0;font-size:10px;color:var(--muted)}
    .rv-q-answer{margin:6px 0 0;font-size:11px;line-height:1.55;color:#24382e;background:#f7faf8;border:1px dashed #dbe6df;border-radius:8px;padding:6px 9px;white-space:pre-wrap;overflow-wrap:anywhere}
    .rv-q-answer.is-empty{color:#8b9a92;font-style:italic}
    .rv-q-tags{display:flex;flex-wrap:wrap;gap:4px;margin-top:6px}
    .rv-tag{font-size:9px;font-weight:900;border-radius:999px;padding:1px 7px;border:1px solid #e3eae5;background:#f1f5f2;color:#3d564a}
    .rv-tag.is-pass{background:#e9f7ef;border-color:#bfe3ce;color:#0a6849}
    .rv-tag.is-fail{background:#fdf3f2;border-color:#f0cfcc;color:#8a1f18}
    .rv-tag.is-risk{background:#fff4d9;border-color:#f0e0bd;color:#855e00}
    .rv-tag.is-type{background:#fff;color:#6b8076}
    .rv-decision{display:grid;grid-template-columns:96px minmax(0,1fr);gap:6px;font-size:11px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .rv-decision:last-child{border-bottom:0}
    .rv-decision span{color:var(--muted);font-weight:700;font-size:10px;text-transform:uppercase;letter-spacing:.6px;padding-top:1px}
    .rv-decision strong{font-weight:700;overflow-wrap:anywhere}
    .rv-signal{display:flex;gap:8px;align-items:flex-start;border:1px solid #f0cfcc;background:#fffbfa;border-radius:9px;padding:7px 9px;margin-bottom:6px;font-size:10px}
    .rv-signal strong{font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:#8a1f18}
    .rv-signal code{font-size:9px;color:#6b8076;overflow-wrap:anywhere}
    .rv-empty{margin:0;font-size:11px;color:var(--muted)}
    @media(max-width:760px){.rv-facts{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>

<div class="rv-hero">
    <div>
        <h4>{{ $reviewer?->full_name ?: ($reviewer?->username ?? 'Reviewer') }}</h4>
        <p>
            {{ $reviewer?->email ?? 'No email' }}
            @if($reviewer?->country_code) · {{ $reviewer->country_code }} @endif
            · review #{{ $review['id'] }}
        </p>
    </div>
    <span class="badge {{ $statusTone === 'green' ? 'green' : ($statusTone === 'red' ? 'red' : 'gold') }}">{{ $review['status_label'] }}</span>
</div>

<div class="rv-facts">
    <div><span>Submitted</span><strong>{{ $review['submitted_at'] ?? 'Not submitted' }}</strong></div>
    <div><span>Time taken</span><strong>{{ $review['duration'] }}</strong></div>
    <div><span>Claimed</span><strong>{{ $review['claimed_at'] ?? '—' }}</strong></div>
    <div><span>Reward</span><strong>{{ $review['reward'] }} {{ $review['reward_currency'] }}</strong></div>
</div>

<div class="rv-panel">
    <h5>Report</h5>
    <div class="rv-decision"><span>Task status</span><strong>{{ str($review['task_status'] ?? 'unknown')->replace('_', ' ')->title() }}</strong></div>
    <div class="rv-decision"><span>Questions</span><strong>{{ array_sum(array_map(fn ($step) => count($step['answers']), $steps)) }} answered</strong></div>
    <div class="rv-decision"><span>Attention checks</span><strong>{{ $attentionTotal === 0 ? 'None in this questionnaire' : ($attentionTotal - $attentionFailed).' of '.$attentionTotal.' passed' }}</strong></div>
    <div class="rv-decision"><span>Risk answers</span><strong>{{ $riskTotal === 0 ? 'None flagged by the questionnaire' : $riskTotal.' flagged answer(s)' }}</strong></div>
    <div class="rv-decision"><span>Campaign</span><strong>{{ $campaign->app?->name ?? 'App #'.$campaign->app_id }} · {{ $campaign->campaign_key }}</strong></div>
</div>

<div class="rv-panel">
    <h5>Decision</h5>
    @if($decision)
        <div class="rv-decision"><span>Outcome</span><strong>{{ str($decision->decision)->title() }}</strong></div>
        <div class="rv-decision"><span>Reason code</span><strong>{{ $decision->reason_code ?: '—' }}</strong></div>
        <div class="rv-decision"><span>Notes</span><strong>{{ $decision->reason ?: '—' }}</strong></div>
        <div class="rv-decision"><span>Decided by</span><strong>{{ $decision->adminModerator?->full_name ?: 'Automated review' }}</strong></div>
        <div class="rv-decision"><span>Decided at</span><strong>{{ $decision->decided_at?->format('d M Y H:i') ?: '—' }}</strong></div>
    @else
        <p class="rv-empty">Awaiting a decision in the moderation queue.</p>
    @endif
</div>

@if($riskSignals->isNotEmpty())
    <div class="rv-panel">
        <h5>Risk signals ({{ $riskSignals->count() }})</h5>
        @foreach($riskSignals as $signal)
            <div class="rv-signal">
                <div style="flex:1;min-width:0">
                    <strong>{{ str($signal->signal_type)->replace('_', ' ') }} · {{ str($signal->severity?->value ?? 'unknown')->title() }}</strong>
                    <div style="margin-top:2px"><code>{{ $signal->signal_key }}</code></div>
                    @if($signal->details)
                        <div style="margin-top:4px;color:#6b4b49">{{ str(json_encode($signal->details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->limit(240) }}</div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endif

<div class="rv-panel">
    <h5>Answers</h5>
    @if(count($steps) === 0)
        <p class="rv-empty">This review has no recorded answers.</p>
    @else
        @foreach($steps as $step)
            <div class="rv-step">
                <p class="rv-step-name">{{ $step['name'] }}</p>
                @foreach($step['answers'] as $answer)
                    <div class="rv-q{{ $answer['risk'] ? ' has-risk' : '' }}">
                        <p class="rv-q-prompt">{{ $answer['prompt'] }}</p>
                        @if($answer['hint'] !== '')
                            <p class="rv-q-hint">{{ $answer['hint'] }}</p>
                        @endif
                        <p class="rv-q-answer{{ $answer['empty'] ? ' is-empty' : '' }}">{{ $answer['display'] }}</p>
                        <div class="rv-q-tags">
                            <span class="rv-tag is-type">{{ $answer['type_label'] }}</span>
                            @if($answer['attention'] !== null)
                                <span class="rv-tag {{ $answer['attention']['passed'] ? 'is-pass' : 'is-fail' }}">
                                    {{ $answer['attention']['passed'] ? '✓ attention check passed' : '✕ attention check failed' }}
                                </span>
                            @endif
                            @if($answer['risk'])
                                <span class="rv-tag is-risk">flagged option</span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
    @endif
</div>
