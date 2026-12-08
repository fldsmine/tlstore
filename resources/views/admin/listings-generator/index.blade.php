@extends('admin.layout', ['title' => 'AI listing generator'])

@push('head')
<style>
    .lg-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .lg-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .lg-alert{display:flex;gap:10px;align-items:flex-start;padding:12px 15px;border-radius:13px;border:1px solid #cfe6d9;background:#f3faf6;color:#1c4a35;font-size:12px;line-height:1.55;margin-bottom:12px}
    .lg-alert strong{font-weight:800}
    .lg-alert.is-warn{border-color:#f0d5a8;background:#fff9ee;color:#7a5310}
    .lg-alert.is-bad{border-color:#f2cbc8;background:#fff2f1;color:#8c2b23}
    .lg-alert a{font-weight:800;text-decoration:underline}
    .lg-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:2px}
    .lg-fact{background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:10px 12px}
    .lg-fact span{display:block;font-size:10px;letter-spacing:.7px;text-transform:uppercase;color:#75867d;font-weight:800}
    .lg-fact strong{display:block;font-size:13px;margin-top:3px;overflow-wrap:anywhere}
    .lg-fact small{display:block;font-size:10.5px;color:var(--muted);margin-top:2px}
    .lg-base{margin-top:12px;padding:10px 12px;border-radius:11px;background:#0f231b;color:#d9efe2;font-size:11.5px;overflow:auto;white-space:nowrap}
    .lg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:14px}
    .lg-agent{display:flex;flex-direction:column;gap:12px}
    .lg-agent-head{display:flex;align-items:flex-start;gap:10px}
    .lg-agent-name{font-size:14px;font-weight:900;letter-spacing:-.2px}
    .lg-agent-model{font-size:11px;color:var(--muted);margin-top:2px;overflow-wrap:anywhere}
    .lg-agent-head .badge{margin-left:auto;flex:0 0 auto}
    .lg-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px 12px;font-size:11px;color:var(--muted)}
    .lg-meta div{display:flex;gap:6px;min-width:0}
    .lg-meta dt{font-weight:800;color:#54655c;flex:0 0 auto}
    .lg-meta dd{margin:0;overflow-wrap:anywhere}
    .lg-missing{margin:8px 0 0;padding-left:18px;display:grid;gap:3px;font-size:11px;line-height:1.5}
    .lg-controls{display:grid;grid-template-columns:1fr 1.4fr;gap:9px}
    .lg-controls label{display:grid;gap:4px;font-size:10px;letter-spacing:.6px;text-transform:uppercase;color:#75867d;font-weight:800}
    .lg-controls select{width:100%;background:#fff;border:1px solid #ccd9d0;border-radius:9px;padding:8px 9px;font-size:12px;font-weight:700;color:var(--ink)}
    .lg-controls select:focus{outline:0;border-color:#2c9b70;box-shadow:0 0 0 3px rgba(44,155,112,.12)}
    .lg-check{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700;color:var(--muted);text-transform:none;letter-spacing:0;grid-column:1/-1}
    .lg-check input{accent-color:var(--green)}
    .lg-command{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10.5px;color:#3d5a4c;background:#f4f7f5;border:1px dashed #cfdcd4;border-radius:9px;padding:7px 9px;overflow-wrap:anywhere}
    .lg-agent .button{width:100%}
    .lg-agent .button[disabled]{opacity:.5;cursor:not-allowed}
    .lg-agent-note{font-size:10.5px;color:var(--muted);margin:0}
    .lg-runs td{vertical-align:top}
    .lg-runs details summary{cursor:pointer;font-weight:700;font-size:11.5px;color:var(--green)}
    .lg-out{margin:8px 0 0;padding:11px 12px;border-radius:10px;background:#0f231b;color:#dcece2;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px;line-height:1.55;white-space:pre-wrap;overflow-wrap:anywhere;max-height:280px;overflow:auto}
    .lg-run-meta{font-size:10.5px;color:var(--muted);margin-top:3px}
    .lg-toast{position:fixed;right:18px;bottom:18px;z-index:60;max-width:min(420px,92vw);background:#102f23;color:#eaf5ee;border-radius:14px;padding:12px 14px;font-size:12px;line-height:1.5;box-shadow:0 18px 40px rgba(16,47,35,.3);display:none}
    .lg-toast.is-open{display:block}
    .lg-toast.is-bad{background:#5c1d18}
    @media(max-width:760px){.lg-grid{grid-template-columns:1fr}.lg-controls{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
<div class="lg-hero">
    <div>
        <div class="eyebrow">Marketplace</div>
        <h2 class="page-title">AI listing generator</h2>
        <p class="page-subtitle" style="margin-bottom:0">
            Every agent that is <strong>configured and ready</strong>, each with its own options and its own run button.
            A press queues <span class="mono">php artisan listings:generate</span> for that one agent and shows you exactly what it printed.
        </p>
    </div>
    <div class="lg-hero-actions">
        <span class="badge {{ $readyCount > 0 ? 'green' : 'red' }}">{{ $readyCount }} of {{ $configuredCount }} agents ready</span>
        <a class="button secondary small" href="{{ $settings_url }}">⚙ Configure agents →</a>
        <a class="button secondary small" href="{{ route('admin.console.index', 'review-templates') }}">Question templates →</a>
    </div>
</div>

@if($preflight['templates'] === 0)
    <div class="lg-alert is-bad">
        <span>⚠</span>
        <div><strong>No published question template.</strong> The command refuses to run without one, so every button below is disabled.
            Publish a review-question template version first — <a href="{{ route('admin.console.index', 'review-templates') }}">open question templates</a>.</div>
    </div>
@endif

@if($agents->isEmpty())
    <div class="lg-alert is-bad">
        <span>⚠</span>
        <div><strong>No agent is ready to use.</strong> This page only lists agents the command can actually call, and none of them has a key yet.
            <a href="{{ $settings_url }}">Add the AI provider keys in System settings</a>, then run
            <span class="mono">php artisan config:clear</span> so this page picks them up.</div>
    </div>
@endif

@if($missing !== [])
    <div class="lg-alert is-warn">
        <span>⚙</span>
        <div>
            <strong>{{ count($missing) }} of {{ $configuredCount }} configured agent(s) cannot be used yet</strong>, so they are not listed below.
            <a href="{{ $settings_url }}">Configure them in System settings → Environment</a> to bring them onto this page.
            <ul class="lg-missing">
                @foreach($missing as $agent)
                    <li><span class="mono">{{ $agent['name'] }}</span> — {{ $agent['reason'] }}</li>
                @endforeach
            </ul>
        </div>
    </div>
@endif

@if($preflight['queue'] === 'sync')
    <div class="lg-alert">
        <span>ℹ</span>
        <div>Queue connection is <strong>sync</strong>, so a run finishes inside the request and the output appears as soon as it returns.</div>
    </div>
@else
    <div class="lg-alert">
        <span>ℹ</span>
        <div>Runs are queued on <strong>{{ $preflight['queue'] }}</strong>: the button answers at once and the output lands here when
            <span class="mono">php artisan queue:work</span> finishes the job. A run left on “Queued” means no worker is consuming the queue.</div>
    </div>
@endif

<section class="card" style="margin-bottom:16px">
    <div class="section-head">
        <div>
            <h2>What a run needs</h2>
            <p class="muted" style="margin:4px 0 0">Checked before the button is offered, so a run cannot fail on something the page already knew.</p>
        </div>
        <span class="badge {{ $preflight['templates'] > 0 ? 'green' : 'red' }}">{{ $preflight['templates'] > 0 ? 'Ready to generate' : 'Blocked' }}</span>
    </div>
    <div class="lg-facts">
        <div class="lg-fact">
            <span>Question templates</span>
            <strong>{{ $preflight['templates'] }} published</strong>
            <small>{{ $preflight['template_names'] === [] ? 'None yet' : implode(', ', $preflight['template_names']) }}</small>
        </div>
        <div class="lg-fact">
            <span>Catalog</span>
            <strong>{{ number_format($preflight['apps']) }} app(s)</strong>
            <small>Titles the agent is told to avoid</small>
        </div>
        <div class="lg-fact">
            <span>Artwork disk</span>
            <strong class="mono">{{ $preflight['disk'] }}</strong>
            <small>{{ $preflight['require_images'] ? 'Required by AI_LISTINGS_REQUIRE_IMAGES' : 'A failed download keeps the listing' }}</small>
        </div>
        <div class="lg-fact">
            <span>Model timeout</span>
            <strong>{{ $preflight['timeout'] }}s</strong>
            <small>Per agent attempt</small>
        </div>
        <div class="lg-fact">
            <span>Listings per run</span>
            <strong>1–{{ $maxCount }}</strong>
            <small>Clamped by ai-listings.max_count</small>
        </div>
        <div class="lg-fact">
            <span>Queue</span>
            <strong class="mono">{{ $preflight['queue'] }}</strong>
            <small>{{ $preflight['queue'] === 'sync' ? 'Runs inline' : 'Needs a running worker' }}</small>
        </div>
    </div>
    <div class="lg-base mono">php artisan listings:generate --count={{ $defaultCount }} --agent={{ $agents->pluck('name')->first() ?? 'openai-mini' }}</div>
</section>

<div class="lg-grid">
    @foreach($agents as $agent)
        <article class="card lg-agent">
            <div class="lg-agent-head">
                <div>
                    <div class="lg-agent-name">{{ $agent['name'] }}</div>
                    <div class="lg-agent-model mono">{{ $agent['model'] }}</div>
                </div>
                <span class="badge green">Ready</span>
            </div>

            <dl class="lg-meta">
                <div><dt>Driver</dt><dd>{{ $agent['driver'] }}</dd></div>
                <div><dt>Weight</dt><dd>{{ $agent['weight'] }}</dd></div>
                <div><dt>Temp</dt><dd>{{ $agent['temperature'] ?? '—' }}</dd></div>
                <div><dt>JSON mode</dt><dd>{{ $agent['json_mode'] ? 'On' : 'Off' }}</dd></div>
                <div style="grid-column:1/-1"><dt>Endpoint</dt><dd class="mono">{{ $agent['base_url'] }}</dd></div>
            </dl>

            <form class="lg-form" data-agent="{{ $agent['name'] }}">
                <div class="lg-controls">
                    <label>Listings
                        <select name="count">
                            @for($count = 1; $count <= $maxCount; $count++)
                                <option value="{{ $count }}" @selected($count === $defaultCount)>{{ $count }}</option>
                            @endfor
                        </select>
                    </label>
                    <label>Artwork
                        <select name="artwork">
                            {{-- Labels come from ListingGenerationRun::ARTWORK_LABELS, so
                                 what the select says and what the run records cannot drift. --}}
                            @foreach($config['artwork'] as $artworkKey => $artworkLabel)
                                <option value="{{ $artworkKey }}">{{ $artworkLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="lg-check"><input type="checkbox" name="dry_run" value="1"> Dry run (print the listing, write nothing)</label>
                </div>

                <div class="lg-command" data-role="command">php artisan listings:generate --count={{ $defaultCount }} --agent={{ $agent['name'] }}</div>

                <button class="button" type="submit" @disabled($preflight['templates'] === 0)>
                    Generate with {{ $agent['name'] }}
                </button>
            </form>

            <p class="lg-agent-note">Writes app, screenshot and review-campaign records; falls through to no other agent.</p>
        </article>
    @endforeach
</div>

<section class="card" style="margin-top:16px">
    <div class="section-head">
        <div>
            <h2>Recent runs</h2>
            <p class="muted" style="margin:4px 0 0" id="LgPendingLine">
                {{ $config['pending'] > 0 ? $config['pending'].' run(s) still working — this table refreshes itself.' : 'Every run has finished. New runs appear here immediately.' }}
            </p>
        </div>
        <button class="button secondary small" type="button" id="LgRefresh">Refresh</button>
    </div>

    <div class="table-wrap">
        <table class="lg-runs">
            <thead>
                <tr>
                    <th>Agent</th>
                    <th>Request</th>
                    <th>Status</th>
                    <th>Command</th>
                    <th>Started</th>
                    <th>Output</th>
                </tr>
            </thead>
            <tbody id="LgRunsBody">
                @forelse($runs as $run)
                    <tr data-run="{{ $run->id }}">
                        <td>
                            <strong>{{ $run->agent }}</strong>
                            <div class="lg-run-meta">{{ $run->admin?->full_name ?? 'System' }}</div>
                        </td>
                        <td>
                            {{ $run->count }} listing(s)
                            <div class="lg-run-meta">{{ $run->artworkLabel() }}{{ $run->dry_run ? ' · dry run' : '' }}</div>
                        </td>
                        <td><span class="badge {{ $run->statusTone() }}" data-role="status">{{ $run->statusLabel() }}</span></td>
                        <td><span class="mono">{{ $run->commandLine() }}</span></td>
                        <td>
                            {{ $run->created_at?->format('d M H:i') }}
                            <div class="lg-run-meta" data-role="duration">{{ $run->durationLabel() ?? '—' }}</div>
                        </td>
                        <td data-role="result">
                            @if(filled($run->output) || filled($run->message))
                                <details>
                                    <summary>{{ $run->headline() }}</summary>
                                    <pre class="lg-out">{{ $run->output ?? $run->message }}</pre>
                                </details>
                            @else
                                <span class="muted">Waiting for the worker…</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr id="LgEmptyRow"><td colspan="6" class="muted">No runs yet. Pick an agent above and press Generate.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<template id="LgRunTemplate">
    <tr>
        <td><strong data-field="agent"></strong><div class="lg-run-meta" data-field="actor"></div></td>
        <td><span data-field="request"></span><div class="lg-run-meta" data-field="artwork"></div></td>
        <td><span class="badge" data-field="status"></span></td>
        <td><span class="mono" data-field="command"></span></td>
        <td><span data-field="started"></span><div class="lg-run-meta" data-field="duration"></div></td>
        <td data-field="result"></td>
    </tr>
</template>

<div class="lg-toast" id="LgToast" role="status" aria-live="polite"></div>
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script>
    window.TL_LISTINGS = @json($config);
</script>
<script src="{{ versioned_asset('js/admin/listings-generator.js') }}"></script>
@endpush
