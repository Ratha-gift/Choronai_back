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
