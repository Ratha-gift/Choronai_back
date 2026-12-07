<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;

/** An Expo push token owned by a staff user or a customer device. */
class DeviceToken extends Model
{
    protected $casts = ['last_seen_at' => 'datetime'];

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
