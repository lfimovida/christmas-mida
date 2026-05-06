<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('rgpd:check-expired')
    ->dailyAt('07:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();
