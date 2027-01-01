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
// app, so the first login of the day is one cache read, not a whole rebuild.
// app timezone is UTC: shop hours are Phnom Penh (UTC+7).
Schedule::command('workspace:warm')->everyTenMinutes()
    ->between('06:00', '20:00')->timezone('Asia/Phnom_Penh')->withoutOverlapping();

// Today's sales so far for every selling branch, sent to Telegram at 21:30
// Phnom Penh time (the app itself runs on UTC).
Schedule::command('telegram:daily-sales-report --today')->dailyAt('21:30')
    ->timezone('Asia/Phnom_Penh')->withoutOverlapping();

