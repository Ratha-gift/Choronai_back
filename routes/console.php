<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Login tokens expire (config/sanctum.php); this deletes the expired rows.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// The workspace change log only needs to cover tabs that were left open; a
// tab behind the retained window gets the whole workspace once instead.
Schedule::command('workspace:prune --days=14')->dailyAt('03:15');

// The database cache keeps expired rows (including large workspace
// snapshots) until they are pruned; clear them often so the table stays
// small instead of holding a day's worth of dead snapshots.
Schedule::command('cache:prune-expired')->everyThirtyMinutes()->withoutOverlapping();

// Build snapshots for owners and recently active users before they open the
// app, so a fresh browser loads one cached snapshot with at most a tiny delta.
// Runs around the clock so early and late logins stay warm too.
Schedule::command('workspace:warm')->everyTenMinutes()->withoutOverlapping();

// Today's sales so far for every selling branch, sent to Telegram at 23:00
// Phnom Penh time (the app itself runs on UTC).
Schedule::command('telegram:daily-sales-report --today')->dailyAt('23:00')
    ->timezone('Asia/Phnom_Penh')->withoutOverlapping();

