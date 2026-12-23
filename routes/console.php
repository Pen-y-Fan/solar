<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('app:backup-database')->daily();
Schedule::command('app:refresh-octopus-tariffs')
    ->dailyAt('16:30')
    ->timezone('Europe/London')
    ->withoutOverlapping();
Schedule::command('solis:inverter-data')
    ->dailyAt('01:00')
    ->timezone('Europe/London')
    ->withoutOverlapping();
Schedule::command('solis:inverter-data --today')
    ->dailyAt('16:30')
    ->timezone('Europe/London')
    ->withoutOverlapping();
Schedule::command('app:generate-strategy')
    ->dailyAt('16:35')
    ->timezone('UTC')
    ->withoutOverlapping();

/*
 * Solcast is fetched every eight hours (UTC). Each run is two minutes later than the previous one so the
 * eight-hour minimum interval of the actual endpoint has always elapsed, whatever second the scheduler fires.
 */
foreach (['00:00', '08:02', '16:04'] as $solcastFetchTime) {
    Schedule::command('app:forecast')
        ->dailyAt($solcastFetchTime)
        ->timezone('UTC')
        ->withoutOverlapping();
}
