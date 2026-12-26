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

// The demo site rebuilds its sample data once a month, so its events never run out
// (SeedDemo keeps every event at least a month ahead). Only when DEMO_OWNER_EMAIL is set:
// it deletes and recreates the "Ticketat Demo" organization. Read through config(), not
// env(): with the config cached (production), env() returns null outside config files.
if ($demoOwner = config('demo.owner')) {
    Schedule::command('demo:seed', ['--owner' => $demoOwner, '--fresh' => true])
        ->monthlyOn(1, '04:00')
        ->timezone('Africa/Cairo')
        ->withoutOverlapping();
}
