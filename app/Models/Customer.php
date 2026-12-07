<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Model
{
    use Concerns\Audited, HasApiTokens;

    protected $hidden = ['mobile_password'];

    /** Tells the People → Mobile Accounts page whether a password was set. */
    protected $appends = ['mobile_has_password'];

    protected $casts = ['mobile_enabled' => 'boolean'];

    public function memberCards(): HasMany
    {
        return $this->hasMany(MemberCard::class);
    }

    public function getMobileHasPasswordAttribute(): bool
    {
        return filled($this->attributes['mobile_password'] ?? null);
    }

    /** Empty text keeps the current password unset instead of hashing "". */
    public function setMobilePasswordAttribute(mixed $value): void
    {
        $this->attributes['mobile_password'] = filled($value) ? Hash::make((string) $value) : null;
    }

    protected static function booted(): void
    {
        // A disabled account or a new password ends every session on the phone.
        static::updated(function (self $customer) {
            if ($customer->wasChanged('mobile_password')
                || ($customer->wasChanged('mobile_enabled') && ! $customer->mobile_enabled)) {
                $customer->tokens()->delete();
            }
            if ($customer->wasChanged('mobile_enabled') && ! $customer->mobile_enabled) {
                DeviceToken::where('owner_type', $customer->getMorphClass())
                    ->where('owner_id', $customer->getKey())
                    ->delete();
            }
        });
        static::deleted(function (self $customer) {
            DeviceToken::where('owner_type', $customer->getMorphClass())
                ->where('owner_id', $customer->getKey())
                ->delete();
        });
    }
}
