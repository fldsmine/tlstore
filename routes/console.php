<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tasks:expire-reservations')->everyMinute();
Schedule::command('payments:expire-intents')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ledger:verify')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('vas:reconcile-pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('listings:generate')
    ->dailyAt('00:30')
    ->withoutOverlapping();
Schedule::command('rankings:check-eligibility')->dailyAt('00:05');
Schedule::command('rankings:reward-monthly')->dailyAt('00:10');
Schedule::command('demo:generate-listings')
    ->dailyAt('00:20')
    ->environments(['local', 'testing', 'staging'])
    ->withoutOverlapping();
	
Schedule::command('app:auto-approve-ad-shares')
    ->everyMinute()
    ->withoutOverlapping();
Schedule::command('app:auto-approve-app-reviews')
    ->everyMinute()
    ->withoutOverlapping();
Schedule::command('app:auto-approve-sponsored-tasks')
    ->everyFiveMinutes()
    ->withoutOverlapping();
// Free proxy trials: warn two days out, close the ones that lapsed.
Schedule::command('app:notify-package-addon-trials')
    ->hourly()
    ->withoutOverlapping();
