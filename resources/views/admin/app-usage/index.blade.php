@extends('admin.layout', ['title' => 'App usage'])

@php
    // Fully qualified names: `use` is not allowed inside a compiled view body.
    $mobile = $summary['mobile_users'];
    $web = $summary['web_users'];
    $split = max(1, $mobile + $web);
    $mobileShare = (int) round($mobile / $split * 100);
    $webShare = 100 - $mobileShare;
    $peak = max(1, (int) $daily->max('users'));
    $members = max(1, (int) $summary['members']);
    $reach = (int) round($summary['app_users'] / $members * 100);
    // A role with app-usage does not necessarily have the Users area, so the
    // member name is only a link when the page behind it would open.
    $canOpenUsers = \App\Features\Admin\Support\AdminPermissions::allows(
        (string) (auth('admin')->user()?->role ?? ''),
        'users',
    );
@endphp

@push('head')
<style>
    .au-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .au-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .au-chips{display:flex;gap:6px;flex-wrap:wrap}
    .au-chip{padding:7px 12px;border-radius:100px;border:1px solid var(--line);background:#fff;font-size:11.5px;font-weight:800;color:var(--muted)}
    .au-chip:hover{border-color:#87bea1;color:var(--green)}
    .au-chip.is-on{background:var(--green);border-color:var(--green);color:#fff}
    .au-tiles{display:grid;gap:12px;grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:16px}
    .au-tile{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);padding:15px 16px}
    .au-tile-label{font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:var(--muted);font-weight:800}
    .au-tile-value{font-size:27px;font-weight:900;line-height:1.1;margin-top:6px;letter-spacing:-.6px}
    .au-tile-note{font-size:11px;color:var(--muted);margin-top:5px}
    .au-tile.is-mobile{border-color:#bfe3cf;background:linear-gradient(180deg,#f4fbf7,#fff)}
    .au-tile.is-web{border-color:#cfe0ea;background:linear-gradient(180deg,#f5fafd,#fff)}
    .au-split{display:flex;height:14px;border-radius:100px;overflow:hidden;background:#eef3ef;margin:14px 0 8px}
    .au-split-mobile{background:linear-gradient(90deg,#0f8a5f,#21a976)}
    .au-split-web{background:linear-gradient(90deg,#3f7f9d,#63a6c4)}
    .au-legend{display:flex;justify-content:space-between;gap:12px;font-size:11px;color:var(--muted);font-weight:700;flex-wrap:wrap}
    .au-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px;vertical-align:middle}
    .au-dot.mobile{background:#159a6a}
    .au-dot.web{background:#4d93b3}
    .au-chart{display:flex;align-items:flex-end;gap:5px;height:170px;padding-top:8px;overflow-x:auto}
    .au-bar{flex:1 1 0;min-width:14px;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:4px;height:100%}
    .au-bar-stack{width:100%;display:flex;flex-direction:column;justify-content:flex-end;height:100%;gap:1px}
    .au-bar-part{width:100%;border-radius:3px 3px 0 0}
    .au-bar-part.mobile{background:#21a976}
    .au-bar-part.web{background:#63a6c4}
    .au-bar-value{font-size:9px;color:var(--muted);font-weight:800;min-height:12px}
    .au-bar-label{font-size:9px;color:#8b9a92;white-space:nowrap;transform:rotate(-0deg)}
    .au-bar.is-today .au-bar-label{color:var(--green);font-weight:900}
    .au-bar.is-today .au-bar-part.mobile{background:#0b7d55}
    .au-panel{display:grid;gap:14px;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);margin-bottom:16px;align-items:start}
    .au-panel > .card{height:100%}
    .au-meter{height:7px;border-radius:100px;background:#eef3ef;overflow:hidden;min-width:80px}
    .au-meter span{display:block;height:100%;background:#21a976;border-radius:100px}
    .au-row-label{font-weight:800;font-size:12px}
    .au-row-sub{font-size:10.5px;color:var(--muted);margin-top:2px}
    .au-empty{padding:16px 4px;color:var(--muted);font-size:12px}
    .au-note{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border-radius:13px;border:1px solid #cfe6d9;background:#f3faf6;color:#1c4a35;font-size:11.5px;line-height:1.6;margin-top:14px}
    .au-note strong{font-weight:900}
    .au-filters{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
    .au-mini{display:grid;gap:10px}
    .au-mini-row{display:flex;justify-content:space-between;align-items:center;gap:10px;font-size:12px;padding:7px 0;border-bottom:1px solid #edf1ee}
    .au-mini-row:last-child{border-bottom:0}
    .au-badge-platform{font-size:10px;font-weight:800;padding:3px 8px;border-radius:100px;background:#eef3ef;color:#4b6a5a}
    @media(max-width:1100px){.au-tiles{grid-template-columns:repeat(2,minmax(0,1fr))}.au-panel{grid-template-columns:1fr}}
    @media(max-width:560px){.au-tiles{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
<div class="au-hero">
    <div>
        <div class="eyebrow">Workspace</div>
        <h2 class="page-title">App usage</h2>
        <p class="page-subtitle" style="margin-bottom:0;max-width:760px">
            Who is using the product, on which client, and when. The phone build and the web build share one API,
            so every signed-in request is counted here — this is the honest answer to “how many members use the
            mobile app?” rather than a guess from downloads.
        </p>
    </div>
    <div class="au-hero-actions">
        <div class="au-chips">
            @foreach($ranges as $range)
                <a class="au-chip {{ $days === $range ? 'is-on' : '' }}"
                   href="{{ route('admin.app-usage.index', ['days' => $range]) }}">{{ $range }} days</a>
            @endforeach
        </div>
    </div>
</div>

<div class="au-tiles">
    <div class="au-tile">
        <div class="au-tile-label">Members using the app</div>
        <div class="au-tile-value">{{ number_format($summary['app_users']) }}</div>
        <div class="au-tile-note">{{ $reach }}% of {{ number_format($summary['members']) }} members · {{ $rangeLabel }}</div>
    </div>
    <div class="au-tile is-mobile">
        <div class="au-tile-label">On the mobile app</div>
        <div class="au-tile-value">{{ number_format($mobile) }}</div>
        <div class="au-tile-note">{{ $mobileShare }}% of app users in this range</div>
    </div>
    <div class="au-tile is-web">
        <div class="au-tile-label">On the web app</div>
        <div class="au-tile-value">{{ number_format($web) }}</div>
        <div class="au-tile-note">{{ $webShare }}% · {{ number_format($summary['both_users']) }} use both</div>
    </div>
    <div class="au-tile">
        <div class="au-tile-label">Active today</div>
        <div class="au-tile-value">{{ number_format($summary['app_users_today']) }}</div>
        <div class="au-tile-note">{{ number_format($summary['app_users_week']) }} in the last 7 days</div>
    </div>
</div>

<div class="au-tiles">
    <div class="au-tile">
        <div class="au-tile-label">Sign-ins</div>
        <div class="au-tile-value">{{ number_format($summary['logins']) }}</div>
        <div class="au-tile-note">{{ number_format($summary['login_users']) }} members · {{ number_format($summary['logins_today']) }} today</div>
    </div>
    <div class="au-tile">
        <div class="au-tile-label">Ever seen</div>
        <div class="au-tile-value">{{ number_format($summary['ever_seen']) }}</div>
        <div class="au-tile-note">Members the API has recorded since tracking began</div>
    </div>
    <div class="au-tile">
        <div class="au-tile-label">Push devices</div>
        <div class="au-tile-value">{{ number_format($summary['push_devices']) }}</div>
        <div class="au-tile-note">{{ number_format($summary['push_members']) }} members · {{ number_format($revokedDevices) }} revoked</div>
    </div>
    <div class="au-tile">
        <div class="au-tile-label">New members</div>
        <div class="au-tile-value">{{ number_format($summary['new_members']) }}</div>
        <div class="au-tile-note">Joined in the {{ $rangeLabel }}</div>
    </div>
</div>

<section class="card" style="margin-bottom:16px">
    <div class="section-head">
        <h2>Mobile or web</h2>
        <span class="muted" style="font-size:11px">{{ $rangeLabel }} · a member can appear in both</span>
    </div>
    <div class="au-split" role="img" aria-label="Mobile {{ $mobileShare }}%, web {{ $webShare }}%">
        <span class="au-split-mobile" style="width:{{ $mobileShare }}%"></span>
        <span class="au-split-web" style="width:{{ $webShare }}%"></span>
    </div>
    <div class="au-legend">
        <span><span class="au-dot mobile"></span>Mobile app · {{ number_format($mobile) }} members</span>
        <span><span class="au-dot web"></span>Web app · {{ number_format($web) }} members</span>
    </div>
    @if($mobile === 0 && $web === 0)
        <p class="au-empty">No app activity recorded in this range yet. Requests from the app appear here as soon as a member signs in.</p>
    @endif
</section>

<section class="card" style="margin-bottom:16px">
    <div class="section-head">
        <h2>Daily active members</h2>
        <span class="muted" style="font-size:11px">Mobile stacked above web · peak {{ number_format($peak) }} in a day</span>
    </div>
    <div class="au-chart">
        @foreach($daily as $day)
            @php $height = (int) round($day['users'] / $peak * 100); @endphp
            <div class="au-bar {{ $day['date'] === now()->toDateString() ? 'is-today' : '' }}"
                 title="{{ $day['label'] }}: {{ $day['users'] }} members ({{ $day['mobile'] }} mobile, {{ $day['web'] }} web)">
                <span class="au-bar-value">{{ $day['users'] > 0 ? $day['users'] : '' }}</span>
                <div class="au-bar-stack" style="height:{{ max(2, $height) }}%">
                    <span class="au-bar-part web" style="height:{{ $day['users'] > 0 ? (int) round($day['web'] / max(1, $day['users']) * 100) : 0 }}%"></span>
                    <span class="au-bar-part mobile" style="height:{{ $day['users'] > 0 ? (int) round($day['mobile'] / max(1, $day['users']) * 100) : 0 }}%"></span>
                </div>
                <span class="au-bar-label">{{ $day['weekday'] }}</span>
            </div>
        @endforeach
    </div>
</section>

<div class="au-panel">
    <section class="card">
        <div class="section-head">
            <h2>Clients in the {{ $rangeLabel }}</h2>
            <span class="muted" style="font-size:11px">Members, not requests</span>
        </div>
        @if($platforms->isEmpty())
            <p class="au-empty">No client has been recorded yet.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Client</th>
                            <th>Members</th>
                            <th>Share</th>
                            <th>Days active</th>
                            <th>Ever seen</th>
                            <th>Sign-ins</th>
                            <th>Last seen</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($platforms as $row)
                            <tr>
                                <td><span class="au-row-label">{{ $row['label'] }}</span></td>
                                <td><strong>{{ number_format($row['users']) }}</strong></td>
                                <td style="min-width:130px">
                                    <div class="au-meter"><span style="width:{{ max(2, $row['share']) }}%"></span></div>
                                    <div class="au-row-sub">{{ $row['share'] }}%</div>
                                </td>
                                <td>{{ number_format($row['active_days']) }}</td>
                                <td>{{ number_format($row['members']) }}</td>
                                <td>{{ number_format($row['logins']) }}</td>
                                <td class="muted">
                                    {{ $row['last_seen_at'] ? \Illuminate\Support\Carbon::parse($row['last_seen_at'])->diffForHumans() : '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="au-note">
            <span>ⓘ</span>
            <div>
                <strong>How a client is identified.</strong> The app sends <span class="mono">X-App-Platform</span>
                and <span class="mono">X-App-Version</span> on every request, which gives Android, iOS, web or desktop
                exactly. Older builds that predate the header are read from the user agent, which can tell the phone
                app from the browser but not the phone's OS — those are counted as “Mobile app (OS not reported)”.
            </div>
        </div>
    </section>

    <div class="au-mini">
        <section class="card">
            <div class="section-head"><h2>How members sign in</h2></div>
            @forelse($methods as $method)
                <div class="au-mini-row">
                    <span>{{ $method['label'] }}</span>
                    <span class="muted"><strong>{{ number_format($method['total']) }}</strong> · {{ number_format($method['users']) }} members</span>
                </div>
            @empty
                <p class="au-empty">No sign-ins recorded in this range.</p>
            @endforelse
        </section>

        <section class="card">
            <div class="section-head"><h2>Push registration</h2></div>
            @forelse($devices as $device)
                <div class="au-mini-row">
                    <span>{{ $device['label'] }}</span>
                    <span class="muted"><strong>{{ number_format($device['devices']) }}</strong> devices · {{ number_format($device['users']) }} members</span>
                </div>
            @empty
                <p class="au-empty">No device has allowed notifications yet.</p>
            @endforelse
        </section>

        <section class="card">
            <div class="section-head"><h2>Builds reporting</h2></div>
            @forelse($versions as $version)
                <div class="au-mini-row">
                    <span>{{ $version['label'] }} <span class="mono">v{{ $version['version'] }}</span></span>
                    <span class="muted">{{ number_format($version['users']) }} members</span>
                </div>
            @empty
                <p class="au-empty">No build has sent its version yet.</p>
            @endforelse
        </section>
    </div>
</div>

<section class="card">
    <div class="section-head">
        <h2>Recent sign-ins</h2>
        <div class="au-filters">
            <a class="au-chip {{ $platformFilter === '' ? 'is-on' : '' }}"
               href="{{ route('admin.app-usage.index', ['days' => $days]) }}">All clients</a>
            @foreach($platformLabels as $key => $label)
                <a class="au-chip {{ $platformFilter === $key ? 'is-on' : '' }}"
                   href="{{ route('admin.app-usage.index', ['days' => $days, 'platform' => $key]) }}">{{ $label }}</a>
            @endforeach
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Member</th><th>Client</th><th>Method</th><th>Build</th><th>Address</th><th>When</th></tr>
            </thead>
            <tbody>
            @forelse($logins as $login)
                <tr>
                    <td>
                        @if($login->user)
                            @if($canOpenUsers)
                                <a class="link" href="{{ route('admin.users.show', $login->user->id) }}">{{ $login->user->full_name }}</a>
                            @else
                                <strong>{{ $login->user->full_name }}</strong>
                            @endif
                            <div class="au-row-sub">{{ '@'.$login->user->username }}</div>
                        @else
                            <span class="muted">Deleted account #{{ $login->user_id }}</span>
                        @endif
                    </td>
                    <td><span class="au-badge-platform">{{ $platformLabels[$login->platform] ?? ucfirst($login->platform) }}</span></td>
                    <td>{{ $login->methodLabel() }}</td>
                    <td class="mono">{{ $login->app_version ? 'v'.$login->app_version : '—' }}</td>
                    <td class="mono">{{ $login->ip_address ?: '—' }}</td>
                    <td class="muted">{{ $login->created_at?->diffForHumans() }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No sign-ins recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination">
        <span>Showing {{ $logins->firstItem() ?? 0 }}–{{ $logins->lastItem() ?? 0 }} of {{ number_format($logins->total()) }} sign-ins</span>
        {{ $logins->links() }}
    </div>
</section>
@endsection
