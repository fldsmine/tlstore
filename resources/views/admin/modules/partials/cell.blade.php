{{--
    One cell of the generic module list (`/admin/modules/{module}`).

    Values come straight off the model, so a column can be:
      * a status (rendered as a badge),
      * a bool (Yes / No),
      * a date or datetime — Eloquent casts these to Carbon, and they used to
        fall through the "is object" branch and print as
        `2026-11-22T06:20:26.000000Z`. They are now a readable `<time>`:
        `22 Nov 2026, 06:20` (or `22 Nov 2026` for a `date` field), with the
        exact value in `datetime` and seconds/timezone/relative in `title`,
      * an ISO-8601 string on a column that is not cast (older rows), which is
        formatted the same way,
      * a JSON blob or a plain string.

    Included with:
        $value  — cell value (a BackedEnum is already unwrapped by the caller)
        $column — column name; `status` gets the badge treatment
        $type   — the module field type for this column, when it has one
--}}
@php
    $moment = null;

    if ($value instanceof \DateTimeInterface) {
        $moment = \Illuminate\Support\Carbon::instance($value);
    } elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) === 1) {
        $moment = \Illuminate\Support\Carbon::parse($value);
    }

    // A `date` field (or a bare YYYY-MM-DD string) has no time to show.
    $dateOnly = $type === 'date'
        || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1);

    $display = $moment?->format($dateOnly ? 'd M Y' : 'd M Y, H:i');
    $tooltip = $moment === null
        ? null
        : ($dateOnly ? $moment->format('d M Y') : $moment->format('d M Y, H:i:s T')).' · '.$moment->diffForHumans();
@endphp
@if ($column === 'status')
    <span class="badge {{ in_array((string) $value, ['active', 'approved', 'paid', 'published'], true) ? 'green' : (in_array((string) $value, ['pending', 'pending_review', 'pending_validation', 'submitted', 'open'], true) ? 'gold' : (in_array((string) $value, ['rejected', 'banned', 'suspended'], true) ? 'red' : '')) }}">{{ str((string) $value)->replace('_', ' ')->title() }}</span>
@elseif (is_bool($value))
    <span class="badge {{ $value ? 'green' : '' }}">{{ $value ? 'Yes' : 'No' }}</span>
@elseif ($moment !== null)
    <time datetime="{{ $moment->toIso8601String() }}" title="{{ $tooltip }}">{{ $display }}</time>
@elseif (is_array($value) || is_object($value))
    <span class="muted">{{ str(json_encode($value))->limit(90) }}</span>
@else
    {{ str((string) ($value ?? '—'))->limit(100) }}
@endif
