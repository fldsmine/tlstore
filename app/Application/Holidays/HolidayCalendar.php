<?php

declare(strict_types=1);

namespace App\Application\Holidays;

use App\Models\Holiday;
use App\Models\SystemSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Answers one question for the whole platform: are app-review and ad-share
 * tasks closed today, and if so, what does a member read?
 *
 * The days come from the `holidays` table; the wording, the resume time and the
 * master switch come from `system_settings` (`holidays.*`), so copy changes take
 * effect without a deploy. Both the API (daily tasks, claims) and the admin
 * console read this class, so the message an operator previews is the message a
 * member receives.
 */
final class HolidayCalendar
{
    public const ENABLED_KEY = 'holidays.enabled';
    public const TITLE_KEY = 'holidays.title';
    public const MESSAGE_KEY = 'holidays.message';
    public const RESUME_TIME_KEY = 'holidays.resume_time';

    public const DEFAULT_TITLE = 'Public holiday';

    /** Tasks resume at this time when the setting is missing or malformed. */
    public const DEFAULT_RESUME_TIME = '08:00';

    /**
     * The default message. Placeholders in braces are filled by {@see compose()}.
     */
    public const DEFAULT_MESSAGE = 'Today, {date}, is {holiday} — a public holiday. '
        .'There are no app review or ad share tasks today. '
        .'Please check back on {resume_day} at {resume_time}.';

    /** Placeholders an operator may use in the message template. */
    public const PLACEHOLDERS = [
        '{holiday}' => 'the holiday name',
        '{note}' => 'what the day stands for',
        '{date}' => 'today, e.g. “1 October 2026”',
        '{day}' => 'the weekday, e.g. “Thursday”',
        '{resume_day}' => 'the next open day',
        '{resume_time}' => 'the resume time',
        '{title}' => 'the headline (e.g. “Public holiday”)',
    ];

    /** Is the break switched on at all? */
    public function enabled(): bool
    {
        return $this->flag(self::ENABLED_KEY, true);
    }

    public function title(): string
    {
        $title = trim((string) $this->raw(self::TITLE_KEY, self::DEFAULT_TITLE));

        return $title === '' ? self::DEFAULT_TITLE : $title;
    }

    public function messageTemplate(): string
    {
        $template = trim((string) $this->raw(self::MESSAGE_KEY, self::DEFAULT_MESSAGE));

        return $template === '' ? self::DEFAULT_MESSAGE : $template;
    }

    /** "HH:MM" as stored, normalised; falls back to 08:00. */
    public function resumeTime(): string
    {
        $raw = trim((string) $this->raw(self::RESUME_TIME_KEY, self::DEFAULT_RESUME_TIME));

        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $raw) === 1
            ? str_pad($raw, 5, '0', STR_PAD_LEFT)
            : self::DEFAULT_RESUME_TIME;
    }

    /**
     * The holiday in force on a day, or null.
     *
     * The master switch is honoured here as well as in {@see status()}: nothing
     * in the platform treats a day as closed unless the operator says so.
     */
    public function on(?CarbonInterface $day = null): ?Holiday
    {
        if (! $this->enabled()) {
            return null;
        }

        $day = $day === null ? CarbonImmutable::now() : CarbonImmutable::instance($day);

        return Holiday::query()
            ->active()
            ->inDisplayOrder()
            ->get()
            ->first(static fn (Holiday $holiday): bool => $holiday->matchesOn($day));
    }

    public function closed(?CarbonInterface $day = null): bool
    {
        return $this->on($day) !== null;
    }

    /**
     * The payload the app and the console both read.
     *
     * Every key is always present so the client never has to guard for a shape
     * change: when the platform is open only `active` is false.
     *
     * @return array<string, mixed>
     */
    public function status(?CarbonInterface $moment = null): array
    {
        $now = $moment === null ? CarbonImmutable::now() : CarbonImmutable::instance($moment);
        $holiday = $this->on($now);

        if ($holiday === null) {
            return [
                'active' => false,
                'title' => $this->title(),
                'holiday' => null,
                'message' => null,
                'date' => null,
                'date_label' => null,
                'resume_at' => null,
                'resume_day' => null,
                'resume_time' => null,
                'applies_to' => ['reviews', 'ad_shares'],
                'checked_at' => $now->toIso8601String(),
            ];
        }

        $resumeDay = $this->nextOpenDay($now);
        $resumeAt = $resumeDay->setTime(
            (int) substr($this->resumeTime(), 0, 2),
            (int) substr($this->resumeTime(), 3, 2),
        );

        $resumeDayLabel = $resumeDay->format('l, j F Y');
        $resumeTimeLabel = $resumeAt->format('g:i A');

        return [
            'active' => true,
            'title' => $this->title(),
            'holiday' => [
                'name' => (string) $holiday->name,
                'note' => $holiday->note,
                'date' => $now->toDateString(),
                'kind' => $holiday->kindLabel(),
                'repeat' => $holiday->repeatLabel(),
            ],
            'message' => $this->compose($holiday, $now, $resumeDayLabel, $resumeTimeLabel),
            'date' => $now->toDateString(),
            'date_label' => $now->format('l, j F Y'),
            'resume_at' => $resumeAt->toIso8601String(),
            'resume_day' => $resumeDayLabel,
            'resume_time' => $resumeTimeLabel,
            'applies_to' => ['reviews', 'ad_shares'],
            'checked_at' => $now->toIso8601String(),
        ];
    }

    /**
     * The first day after `$moment` that is not a holiday.
     *
     * A weekly break makes this more than "tomorrow": if every Thursday is
     * closed, a Thursday still resolves to the Friday.
     */
    public function nextOpenDay(CarbonInterface $moment): CarbonImmutable
    {
        $day = CarbonImmutable::instance($moment)->startOfDay();

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $day = $day->addDay();

            if ($this->on($day) === null) {
                return $day;
            }
        }

        // Pathological config (nothing open in two months): still give the app
        // an answer rather than an infinite loop.
        return CarbonImmutable::instance($moment)->startOfDay()->addDay();
    }

    /** Fill the template's placeholders for one holiday. */
    public function compose(Holiday $holiday, CarbonInterface $day, string $resumeDayLabel, string $resumeTimeLabel): string
    {
        $message = strtr($this->messageTemplate(), [
            '{holiday}' => (string) $holiday->name,
            '{note}' => (string) ($holiday->note ?? ''),
            '{date}' => CarbonImmutable::instance($day)->format('j F Y'),
            '{day}' => CarbonImmutable::instance($day)->format('l'),
            '{resume_day}' => $resumeDayLabel,
            '{resume_time}' => $resumeTimeLabel,
            '{title}' => $this->title(),
        ]);

        // A template that used {note} on a day without one leaves a double
        // space behind. Collapse runs of spaces, never the operator's newlines.
        $message = (string) preg_replace('/ {2,}/', ' ', $message);

        return trim(implode("\n", array_map('trim', explode("\n", $message))), " \t-—");
    }

    // ------------------------------------------------------------------ reads

    private function flag(string $key, bool $default): bool
    {
        $value = $this->raw($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_array($value)) {
            $value = $value['value'] ?? $value['enabled'] ?? $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Read a setting tolerantly.
     *
     * The settings page writes every value through the model, whose `array`
     * cast stores a text setting as JSON (so `holidays.resume_time` is the
     * column `"08:00"`). Reading the model therefore hands back the value the
     * operator typed — `'08:00'`, not `'"08:00"'` — and arrays come back whole.
     *
     * A row written straight to the table (a seeder, a migration, a test) is
     * not JSON, and the cast decodes it to null; that case falls back to the
     * raw column and unwraps it by hand. `SystemSetting::get()`/`gs()` are
     * deliberately avoided: they read the config cache, which is not refreshed
     * when the settings page saves.
     */
    private function raw(string $key, mixed $default): mixed
    {
        $row = SystemSetting::query()->where('setting_key', $key)->first(['setting_key', 'value']);

        if ($row === null) {
            return $default;
        }

        $value = $row->value;

        if ($value !== null) {
            // Some writers nest the payload one level down (`{"value": ...}`).
            return is_array($value) ? ($value['value'] ?? $value) : $value;
        }

        $value = $row->getRawOriginal('value');

        if (! is_string($value)) {
            return $value ?? $default;
        }

        $decoded = json_decode(trim($value), true);

        if (json_last_error() === JSON_ERROR_NONE) {
            return is_array($decoded) ? ($decoded['value'] ?? $decoded) : $decoded;
        }

        return trim($value);
    }
}
