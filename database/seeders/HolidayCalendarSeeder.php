<?php

namespace Database\Seeders;

use App\Application\Holidays\HolidayCatalog;
use App\Models\Holiday;
use Illuminate\Database\Seeder;

/**
 * The recognised national holiday calendar, for this year and the next.
 *
 * Deliberately **not** part of {@see DatabaseSeeder}: a seeded calendar closes
 * the member task boards on real public holidays, and that is an operator's
 * decision, not something an install or a test run should switch on by itself.
 *
 * Run it by hand:
 *
 *     php artisan db:seed --class=HolidayCalendarSeeder
 *
 * Safe to run again: {@see HolidayCatalog::import()} only adds days that are
 * missing and never edits a row an operator changed. Next year, either run this
 * again or press “Import calendar” on the admin page.
 */
class HolidayCalendarSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = app(HolidayCatalog::class);
        $year = (int) now()->year;

        foreach ([$year, $year + 1] as $target) {
            $result = $catalog->import($target);

            $this->command?->info(sprintf(
                '%d: %d day(s) added, %d already present (%d in the calendar).',
                $target,
                $result['created'],
                $result['kept'],
                $result['days'],
            ));
        }

        $this->command?->info(sprintf(
            'The break applies only while %s is on; change the message and resume time in System settings → Public holidays.',
            \App\Application\Holidays\HolidayCalendar::ENABLED_KEY,
        ));

        $this->command?->info('Holidays on file: '.Holiday::query()->count().'.');
    }
}
