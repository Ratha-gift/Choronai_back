<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScaleJob extends Model
{
    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'sent_at' => 'datetime',
        'done_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(ScaleDevice::class, 'device_id');
    }
}