<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// S-ryhmä receipts cannot be fetched on a schedule — an S-Etukortti login lasts
// only 30–45 minutes — so the schedule only reminds the user to send /sgroup.
// Needs the server cron to call `schedule:run` every minute (see CLAUDE.md).
Schedule::command('sgroup:remind')->weeklyOn(0, '18:00')->timezone('Europe/Helsinki');
