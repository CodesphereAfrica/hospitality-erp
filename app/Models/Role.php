<?php

namespace App\Models;

class Role extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['permissions' => 'array', 'is_system' => 'boolean'];
    }

    public function memberships() { return $this->hasMany(Membership::class); }
}
