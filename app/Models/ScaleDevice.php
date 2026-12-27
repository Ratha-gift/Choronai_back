<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ScaleDevice extends Model
{
    protected $casts = [
        'enabled' => 'boolean',
        'port' => 'integer',
        'baud' => 'integer',
        'pairing_expires_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    protected $hidden = ['token_hash', 'pairing_code', 'pairing_expires_at'];

    public function jobs(): HasMany
    {
        return $this->hasMany(ScaleJob::class, 'device_id');
    }
}