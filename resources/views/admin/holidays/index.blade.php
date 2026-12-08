@extends('admin.layout', ['title' => 'Public holidays'])

@php
    // Fully qualified names: a `use` statement is not allowed inside a
    // compiled view body, so the classes are named in full.
    $kindLabels = \App\Models\Holiday::KINDS;
    $weekdays = \App\Models\Holiday::WEEKDAYS;
    $formKind = (string) old('kind', $editing?->kind() ?? \App\Models\Holiday::KIND_ANNUAL);
@endphp

@push('head')
<style>
    .ph-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .ph-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .ph-alert{display:flex;gap:10px;align-items:flex-start;padding:12px 15px;border-radius:13px;border:1px solid #f0d5a8;background:#fff9ee;color:#7a5310;font-size:12px;line-height:1.55;margin-bottom:14px}
    .ph-alert a{font-weight:800;text-decoration:underline}
    .ph-today{display:grid;gap:10px}
    .ph-today-head{display:flex;align-items:center;gap:9px;flex-wrap:wrap;font-size:15px;font-weight:900;letter-spacing:-.2px}
    .ph-today-note{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .ph-preview{padding:13px 15px;border-radius:12px;background:#0f231b;color:#dcece2;font-size:12.5px;line-height:1.65;white-space:pre-wrap;overflow-wrap:anywhere}
    .ph-meta{display:flex;gap:16px;flex-wrap:wrap;font-size:11.5px;color:var(--muted);font-weight:700}
    .ph-meta strong{color:var(--ink)}
    .ph-open{display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:13px;border:1px solid #cfe6d9;background:#f3faf6;color:#1c4a35;font-size:12px}
    .ph-open-icon{width:34px;height:34px;border-radius:11px;background:rgba(255,255,255,.7);display:grid;place-items:center;font-size:16px;flex:0 0 auto}
    .ph-form .field-help{font-size:10.5px;color:var(--muted)}
    .ph-form [data-when]{display:none}
    .ph-form [data-when].is-shown{display:grid}
    .ph-table td{vertical-align:middle}
    .ph-name{font-weight:800}
    .ph-sub{font-size:10.5px;color:var(--muted);margin-top:2px}
    .ph-actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
    .ph-empty{padding:22px 4px;color:var(--muted);font-size:12px}
    .ph-import{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap}
    .ph-import .field{width:140px}
    @media(max-width:760px){.ph-actions{flex-direction:column;align-items:flex-start}}
</style>
@endpush

@section('content')
<div class="ph-hero">
    <div>
        <div class="eyebrow">Marketplace</div>
        <h2 class="page-title">Public holidays</h2>
        <p class="page-subtitle" style="margin-bottom:0">
            The days the app review and ad share boards close. Members still browse listings, but starting
            a task shows the holiday message below with the time tasks resume — no task is issued and none is paid for.
        </p>
    </div>
    <div class="ph-hero-actions">
        <span class="badge {{ $status['active'] ? 'gold' : 'green' }}">{{ $status['active'] ? 'Closed today' : 'Open today' }}</span>
        <a class="button secondary small" href="{{ $settingsUrl }}">⚙ Message &amp; resume time →</a>
    </div>
</div>

@unless($break['enabled'])
    <div class="ph-alert">
        <span>⚠</span>
        <div><strong>The holiday break is switched off.</strong> No day below closes the boards until it is enabled —
            <a href="{{ $settingsUrl }}">switch the holiday break on in System settings</a>.</div>
    </div>
@endunless

<section class="card" style="margin-bottom:14px">
    <div class="section-head">
        <div>
            <h2>Today</h2>
            <p class="muted" style="margin:4px 0 0">Exactly what members see, composed from the day and the message in System settings.</p>
        </div>
        <span class="badge {{ $status['active'] ? 'gold' : 'green' }}">{{ $status['active'] ? $status['holiday']['name'] : 'Working day' }}</span>
    </div>

    @if($status['active'])
        <div class="ph-today">
            <div class="ph-today-head">
                {{ $status['holiday']['name'] }}
                <span class="badge">{{ $status['holiday']['repeat'] }}</span>
                <span class="badge">{{ $status['date_label'] }}</span>
            </div>
            @if(filled($status['holiday']['note']))
                <p class="ph-today-note">{{ $status['holiday']['note'] }}</p>
            @endif
            <div class="ph-preview">{{ $status['message'] }}</div>
            <div class="ph-meta">
                <span>Headline: <strong>{{ $status['title'] }}</strong></span>
                <span>Tasks resume: <strong>{{ $status['resume_day'] }} at {{ $status['resume_time'] }}</strong></span>
                <span>Applies to: <strong>app reviews &amp; ad shares</strong></span>
            </div>
        </div>
    @else
        <div class="ph-open">
            <div class="ph-open-icon">✓</div>
            <div>
                <strong>Tasks are running normally today.</strong>
                @if($nextHoliday !== null)
                    The next break is <strong>{{ $nextHoliday['holiday']->name }}</strong>
                    on {{ $nextHoliday['date']->format('l, j F Y') }}
                    ({{ $nextHoliday['holiday']->repeatLabel() }}).
                @else
                    No further holiday is configured.
                @endif
            </div>
        </div>
    @endif
</section>

<section class="card" style="margin-bottom:14px" id="holiday-form">
    <div class="section-head">
        <div>
            <h2>{{ $editing ? 'Edit “'.$editing->name.'”' : 'Add a holiday' }}</h2>
            <p class="muted" style="margin:4px 0 0">
                A day can repeat every week, happen once, or come round every year. Only app reviews and ad shares close.
            </p>
        </div>
        @if($editing)
            <a class="button secondary small" href="{{ route('admin.holidays.index') }}">Cancel edit</a>
        @endif
    </div>

    <form method="POST" class="ph-form" id="HolidayForm"
          action="{{ $editing ? route('admin.holidays.update', $editing) : route('admin.holidays.store') }}">
        @csrf
        @if($editing) @method('PATCH') @endif

        <div class="form-grid">
            <div class="field">
                <label for="phName">Holiday name</label>
                <input class="input" id="phName" name="name" maxlength="120" required
                       value="{{ old('name', $editing?->name) }}" placeholder="e.g. Independence Day">
            </div>

            <div class="field">
                <label for="phKind">Repeats</label>
                <select class="select" id="phKind" name="kind">
                    @foreach($kindLabels as $value => $label)
                        <option value="{{ $value }}" @selected($formKind === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <span class="field-help">“Every week” uses the weekday; the other two use the date.</span>
            </div>

            <div class="field" data-when="weekly">
                <label for="phWeekday">Day of the week</label>
                <select class="select" id="phWeekday" name="weekday">
                    @foreach($weekdays as $value => $label)
                        <option value="{{ $value }}" @selected((int) old('weekday', $editing?->weekday ?? 0) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <span class="field-help">The board closes every week on this day.</span>
            </div>

            <div class="field" data-when="dated">
                <label for="phDate">Date</label>
                <input class="input" type="date" id="phDate" name="observed_on"
                       value="{{ old('observed_on', $editing?->observed_on?->toDateString()) }}">
                <span class="field-help">The year is ignored when the day repeats every year.</span>
            </div>

            <div class="field full">
                <label for="phNote">What the day stands for</label>
                <input class="input" id="phNote" name="note" maxlength="500"
                       value="{{ old('note', $editing?->note) }}"
                       placeholder="Shown to members under the holiday name, e.g. “Marks independence from Britain in 1960.”">
            </div>

            <label class="checkline field full">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                Observed — untick to keep the day on file but stop it closing the boards
            </label>
        </div>

        <div class="row-actions" style="margin-top:14px">
            <button class="button" type="submit">{{ $editing ? 'Save changes' : 'Add holiday' }}</button>
        </div>
    </form>
</section>

<section class="card" style="margin-bottom:14px">
    <div class="section-head">
        <div>
            <h2>Weekly breaks</h2>
            <p class="muted" style="margin:4px 0 0">A weekday that closes the boards every week.</p>
        </div>
        <span class="badge">{{ $weekly->count() }}</span>
    </div>

    @if($weekly->isEmpty())
        <p class="ph-empty">No weekly break yet. Add one above with “Every week”.</p>
    @else
        <div class="table-wrap">
            <table class="ph-table">
                <thead>
                    <tr><th>Day</th><th>Holiday</th><th>What it stands for</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    @foreach($weekly as $holiday)
                        <tr>
                            <td><strong>{{ $holiday->repeatLabel() }}</strong></td>
                            <td class="ph-name">{{ $holiday->name }}</td>
                            <td class="muted">{{ $holiday->note ?: '—' }}</td>
                            <td>
                                <span class="badge {{ $holiday->is_active ? 'green' : '' }}">{{ $holiday->is_active ? 'Observed' : 'Ignored' }}</span>
                            </td>
                            <td>
                                <div class="ph-actions">
                                    <a class="button secondary small" href="{{ route('admin.holidays.index', ['edit' => $holiday->id]) }}#holiday-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.holidays.toggle', $holiday) }}" class="inline-form">
                                        @csrf
                                        <button class="button secondary small" type="submit">{{ $holiday->is_active ? 'Ignore' : 'Observe' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.holidays.destroy', $holiday) }}" class="inline-form"
                                          onsubmit="return confirm('Remove this weekly break?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="button danger small" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="card" style="margin-bottom:14px">
    <div class="section-head">
        <div>
            <h2>One-off &amp; yearly days</h2>
            <p class="muted" style="margin:4px 0 0">A single date, or a date that comes round every year.</p>
        </div>
        <span class="badge">{{ $dated->count() }}</span>
    </div>

    @if($dated->isEmpty())
        <p class="ph-empty">No dated holiday yet. Import the calendar below, or add one above.</p>
    @else
        <div class="table-wrap">
            <table class="ph-table">
                <thead>
                    <tr><th>Date</th><th>Holiday</th><th>Repeats</th><th>What it stands for</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    @foreach($dated as $holiday)
                        <tr>
                            <td>
                                <strong>{{ $holiday->observed_on?->format('j M') }}</strong>
                                <div class="ph-sub">{{ $holiday->observed_on?->format('Y') }}</div>
                            </td>
                            <td class="ph-name">{{ $holiday->name }}</td>
                            <td><span class="badge {{ $holiday->recurs_annually ? 'green' : '' }}">{{ $holiday->kindLabel() }}</span></td>
                            <td class="muted">{{ $holiday->note ?: '—' }}</td>
                            <td>
                                <span class="badge {{ $holiday->is_active ? 'green' : '' }}">{{ $holiday->is_active ? 'Observed' : 'Ignored' }}</span>
                            </td>
                            <td>
                                <div class="ph-actions">
                                    <a class="button secondary small" href="{{ route('admin.holidays.index', ['edit' => $holiday->id]) }}#holiday-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.holidays.toggle', $holiday) }}" class="inline-form">
                                        @csrf
                                        <button class="button secondary small" type="submit">{{ $holiday->is_active ? 'Ignore' : 'Observe' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.holidays.destroy', $holiday) }}" class="inline-form"
                                          onsubmit="return confirm('Remove this holiday day?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="button danger small" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="card">
    <div class="section-head">
        <div>
            <h2>Import the national calendar</h2>
            <p class="muted" style="margin:4px 0 0">
                Adds the recognised Nigerian public holidays for a year: New Year, Workers' Day, Democracy Day,
                Independence Day, Christmas and Boxing Day (every year), plus Good Friday, Easter Monday and the
                Islamic observances published for that year. Anything already on file is left exactly as it is.
            </p>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.holidays.import') }}" class="ph-import">
        @csrf
        <div class="field">
            <label for="phYear">Year</label>
            <input class="input" type="number" id="phYear" name="year" min="2020" max="2100"
                   value="{{ old('year', $importYear) }}" required>
        </div>
        <button class="button" type="submit">Import calendar</button>
    </form>
</section>
@endsection

@push('scripts')
<script src="{{ versioned_asset('js/admin/holidays.js') }}"></script>
@endpush
