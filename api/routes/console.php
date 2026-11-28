<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Release unpaid spots as soon as their payment window ends.
Schedule::command('registrations:expire')->everyMinute()->withoutOverlapping();
