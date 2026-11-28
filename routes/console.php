<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Login tokens expire (config/sanctum.php); this deletes the expired rows.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
