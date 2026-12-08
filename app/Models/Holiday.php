<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One day the platform closes for app-review and ad-share tasks.
 *
 * Three shapes, distinguished by which columns are set:
 *   - every week  → `weekday` (0 = Sunday), no date;
 *   - one-off     → `observed_on`, `recurs_annually = false`;
 *   - every year  → `observed_on`, `recurs_annually = true`.
 *
 * `note` is "what the day stands for" — it travels to the member inside the
 * holiday message, so the app never has to explain a day by name alone.
 */
class Holiday extends Model
{
    public const KIND_WEEKLY = 'weekly';
    public const KIND_ONCE = 'once';
    public const KIND_ANNUAL = 'annual';

    /** Labels for the console's "repeat" picker, keyed by the stored kind. */
    public const KINDS = [
        self::KIND_WEEKLY => 'Every week',
        self::KIND_ONCE => 'One-off day',
        self::KIND_ANNUAL => 'Every year',
    ];

    /** Monday-first labels for the weekday picker. */
    public const WEEKDAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        0 => 'Sunday',
    ];

    protected $fillable = [
        'name', 'note', 'weekday', 'observed_on', 'recurs_annually', 'is_active',
    ];

    protected $casts = [
        'weekday' => 'integer',
        'observed_on' => 'date',
        'recurs_annually' => 'boolean',
        'is_active' => 'boolean',
    ];

    /** Which of the three shapes this row is. */
    public function kind(): string
    {
        if ($this->weekday !== null) {
            return self::KIND_WEEKLY;
        }

        return $this->recurs_annually ? self::KIND_ANNUAL : self::KIND_ONCE;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind()] ?? $this->kind();
    }

    /** "Every Thursday", "25 December (every year)", "1 October 2026 only". */
    public function repeatLabel(): string
    {
        if ($this->kind() === self::KIND_WEEKLY) {
            return 'Every '.(self::WEEKDAYS[(int) $this->weekday] ?? 'week');
        }

        $date = $this->observed_on;

        if ($date === null) {
            return $this->kindLabel();
        }

        return $this->recurs_annually
            ? $date->format('j F').' (every year)'
            : $date->format('j F Y').' only';
    }

    /** Does this holiday fall on the day given? */
    public function matchesOn(CarbonInterface $day): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->weekday !== null) {
            return (int) $day->dayOfWeek === (int) $this->weekday;
        }

        if ($this->observed_on === null) {
            return false;
        }

        return $this->recurs_annually
            ? ((int) $day->month === (int) $this->observed_on->month
                && (int) $day->day === (int) $this->observed_on->day)
            : $day->toDateString() === $this->observed_on->toDateString();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Weekly breaks first, then the dated ones in calendar order. */
    public function scopeInDisplayOrder(Builder $query): Builder
    {
        return $query->orderByRaw('weekday is null')->orderBy('weekday')->orderBy('observed_on')->orderBy('name');
    }
}
