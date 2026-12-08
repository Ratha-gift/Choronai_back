<?php

namespace App\Models;

/** A message broadcast to the app from Settings → Mobile App. */
class PushBroadcast extends Model
{
    protected $casts = [
        'sent_count' => 'integer',
        'failed_count' => 'integer',
    ];
}
