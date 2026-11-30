<?php

use App\Models\OutboxEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Release unpaid spots as soon as their payment window ends.
Schedule::command('registrations:expire')->everyMinute()->withoutOverlapping();

// Published integration events are kept a few days, then deleted (config/integration.php).
Schedule::command('model:prune', ['--model' => [OutboxEvent::class]])->daily();
