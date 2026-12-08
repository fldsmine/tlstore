<?php

declare(strict_types=1);

namespace App\Application\Holidays;

use App\Models\Holiday;
use Carbon\CarbonImmutable;

/**
 * The recognised national holidays, ready to import into `holidays`.
 *
 * Fixed-date days recur every year, so one import covers all future calendars.
 * The movable ones are per-year facts and are inserted as one-off days:
 *   - Easter is computed (Good Friday / Easter Monday);
 *   - the Islamic observances move with the lunar year and are published here
 *     as the Nigerian federal dates for the years below — they remain subject
 *     to moon sighting, which the note says.
 *
 * The console's "Import the calendar" button and the seeder both go through
 * {@see import()}, which never duplicates a day an operator already has.
 */
final class HolidayCatalog
{
    /**
     * Fixed-date public holidays, repeating every year.
     *
     * @var list<array{name: string, note: string, month: int, day: int}>
     */
    public const ANNUAL = [
        ['name' => "New Year's Day", 'note' => 'The first day of the year.', 'month' => 1, 'day' => 1],
        ['name' => "Workers' Day", 'note' => 'Honours Nigerian workers and their unions.', 'month' => 5, 'day' => 1],
        ['name' => 'Democracy Day', 'note' => 'Marks the return to civilian rule in 1999.', 'month' => 6, 'day' => 12],
        ['name' => 'Independence Day', 'note' => 'Marks independence from Britain in 1960.', 'month' => 10, 'day' => 1],
        ['name' => 'Christmas Day', 'note' => 'Christian celebration of the birth of Jesus Christ.', 'month' => 12, 'day' => 25],
        ['name' => 'Boxing Day', 'note' => 'The day after Christmas, observed as a public holiday.', 'month' => 12, 'day' => 26],
    ];

    /**
     * Movable Islamic observances, per year.
     *
     * @var array<string, array<string, string>>
     */
    public const ISLAMIC = [
        'Eid al-Fitr' => [
            'note' => 'Marks the end of Ramadan. Date follows the moon sighting.',
            '2025' => '2025-03-30',
            '2026' => '2026-03-20',
            '2027' => '2027-03-10',
        ],
        'Eid al-Adha' => [
            'note' => 'The festival of sacrifice. Date follows the moon sighting.',
            '2025' => '2025-06-06',
            '2026' => '2026-05-27',
            '2027' => '2027-05-17',
        ],
        'Eid al-Maulud' => [
            'note' => 'Marks the birth of the Prophet Muhammad. Date follows the moon sighting.',
            '2025' => '2025-09-05',
            '2026' => '2026-08-25',
            '2027' => '2027-08-15',
        ],
    ];

    /**
     * Every holiday worth having for one year.
     *
     * @return list<array{name: string, note: string, observed_on: string, recurs_annually: bool}>
     */
    public function forYear(int $year): array
    {
        $days = [];

        foreach (self::ANNUAL as $holiday) {
            $days[] = [
                'name' => $holiday['name'],
                'note' => $holiday['note'],
                'observed_on' => sprintf('%04d-%02d-%02d', $year, $holiday['month'], $holiday['day']),
                'recurs_annually' => true,
            ];
        }

        $easter = $this->easterSunday($year);

        $days[] = [
            'name' => 'Good Friday',
            'note' => 'The Friday before Easter Sunday.',
            'observed_on' => $easter->subDays(2)->toDateString(),
            'recurs_annually' => false,
        ];
        $days[] = [
            'name' => 'Easter Monday',
            'note' => 'The Monday after Easter Sunday.',
            'observed_on' => $easter->addDay()->toDateString(),
            'recurs_annually' => false,
        ];

        foreach (self::ISLAMIC as $name => $dates) {
            $date = $dates[(string) $year] ?? null;

            if ($date === null) {
                continue;
            }

            $days[] = [
                'name' => $name,
                'note' => (string) $dates['note'],
                'observed_on' => $date,
                'recurs_annually' => false,
            ];
        }

        usort($days, static fn (array $a, array $b): int => strcmp($a['observed_on'], $b['observed_on']));

        return $days;
    }

    /**
     * Insert what is missing for a year; never touch what an operator edited.
     *
     * @return array{year: int, created: int, kept: int, days: int, created_ids: list<int>}
     */
    public function import(int $year): array
    {
        $created = 0;
        $kept = 0;
        $createdIds = [];

        foreach ($this->forYear($year) as $day) {
            $query = Holiday::query()->where('name', $day['name']);

            // An annual day is identified by its name alone; a dated one also
            // needs the date, so importing 2027 keeps 2026's Eid rows.
            $existing = $day['recurs_annually']
                ? $query->where('recurs_annually', true)->first()
                : $query->whereDate('observed_on', $day['observed_on'])->first();

            if ($existing !== null) {
                $kept++;

                continue;
            }

            $createdIds[] = (int) Holiday::query()->create([
                'name' => $day['name'],
                'note' => $day['note'],
                'observed_on' => $day['observed_on'],
                'recurs_annually' => $day['recurs_annually'],
                'is_active' => true,
            ])->id;
            $created++;
        }

        return [
            'year' => $year,
            'created' => $created,
            'kept' => $kept,
            'days' => count($this->forYear($year)),
            'created_ids' => $createdIds,
        ];
    }

    /**
     * Easter Sunday (Gregorian computus, Meeus/Jones/Butcher).
     *
     * Computed here rather than through `easter_date()` so the calendar does not
     * depend on the optional calendar extension.
     */
    public function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($year, $month, $day)->startOfDay();
    }
}
