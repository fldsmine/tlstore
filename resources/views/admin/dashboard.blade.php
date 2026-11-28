@extends('admin.layout')

@section('content')

<div class="eyebrow">Platform operations</div>

<h2 class="page-title">
    Good {{ now()->format('A') === 'AM' ? 'morning' : 'day' }},
    {{ $admin->full_name }}
</h2>

<p class="page-subtitle">
    Review platform health and clear work awaiting administrator decisions.
</p>

<div class="grid metric-grid">

    @foreach($metrics as $metric)

        @php
            $icon = match($metric['icon']) {
                'people' => '♙',
                'subscriptions' => '◷',
                'reviews' => '✓',
                'campaign' => '↗',
                'deposits' => '＋',
                'withdrawals' => '↙',
                'orders' => '▣',
                'reports' => '⚑',
                default => '·',
            };
        @endphp

        @if(!empty($metric['url']))

            <a class="card metric-card"
               href="{{ $metric['url'] }}"
               style="text-decoration:none;color:inherit">

                <span class="metric-icon">{{ $icon }}</span>

                <div>
                    <div class="metric-label">{{ $metric['label'] }}</div>
                    <div class="metric-value">
                        {{ number_format($metric['value']) }}
                    </div>
                </div>

            </a>

        @else

            <article class="card metric-card">

                <span class="metric-icon">{{ $icon }}</span>

                <div>
                    <div class="metric-label">{{ $metric['label'] }}</div>
                    <div class="metric-value">
                        {{ number_format($metric['value']) }}
                    </div>
                </div>

            </article>

        @endif

    @endforeach

</div>

<div class="grid quick-grid" style="margin-bottom:18px">

    @foreach($pendingModules as $pendingModule)

        @php
            $definition = config('admin.modules.' . $pendingModule);
        @endphp

        @if($definition)

            <a class="quick-link"
               href="{{ route('admin.modules.index', $pendingModule) }}">

                <span>
                    <strong>{{ $definition['label'] }}</strong>
                    <small>Open queue and review records</small>
                </span>

                <span class="link">Review →</span>

            </a>

        @endif

    @endforeach

</div>

<section class="card">

    <div class="section-head">
        <h2>Recent administrator activity</h2>

        <a class="link"
           href="{{ route('admin.modules.index', 'audit-logs') }}">
            View audit log
        </a>
    </div>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Action</th>
                    <th>Record</th>
                    <th>Administrator</th>
                    <th>Time</th>
                </tr>
            </thead>

            <tbody>

                @forelse($recentAudit as $log)

                    <tr>

                        <td>
                            <strong>
                                {{ str_replace(['.', '_'], [' · ', ' '], $log->action) }}
                            </strong>
                        </td>

                        <td>
                            {{ $log->entity_type }} #{{ $log->entity_id }}
                        </td>

                        <td>
                            {{ $log->adminActor?->full_name ?? 'System' }}
                        </td>

                        <td>
                            {{ $log->created_at?->diffForHumans() }}
                        </td>

                    </tr>

                @empty

                    <tr>
                        <td colspan="4" class="muted">
                            No activity recorded yet.
                        </td>
                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

</section>

@endsection