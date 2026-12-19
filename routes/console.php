<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('golden-club:expire-points')->daily();

// Sale Agent app "Aaj ka Kaam" reminders (morning/evening summary, timed
// promises). Each one is sent once; see SendAgentTaskReminders.
Schedule::command('agents:task-reminders')->everyFiveMinutes()->withoutOverlapping();
