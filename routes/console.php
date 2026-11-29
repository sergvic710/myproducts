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

// Lidl Plus receipts arrive on their own: the refresh token from the last /lidl
// login renews the access, and each run also keeps that token in use.
// Off the hour, every four hours (01:17, 05:17, …), so it never runs at :00.
Schedule::command('lidl:sync')->cron('17 1-23/4 * * *')->timezone('Europe/Helsinki')->withoutOverlapping();
