<?php

namespace App\Models;

class UserGroup extends Model
{
    use Concerns\Audited;

    protected $casts = ['permissions' => 'array', 'is_owner' => 'boolean'];

    public function allows(string $permission): bool
    {
        return $this->is_owner || in_array($permission, $this->permissions ?? [], true);
    }

    /** Any permission inside a module, e.g. `settings` matches `settings.pos`. */
    public function allowsModule(string $module): bool
    {
        return $this->is_owner || collect($this->permissions ?? [])->contains(
            fn ($permission) => is_string($permission) && str_starts_with($permission, $module.'.')
        );
    }
}
