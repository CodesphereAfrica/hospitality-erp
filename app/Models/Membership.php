<?php

namespace App\Models;

class Membership extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['property_ids' => 'array', 'preferences' => 'array', 'is_active' => 'boolean'];
    }

    public function role() { return $this->belongsTo(Role::class); }

    public function user() { return $this->belongsTo(User::class, 'user_id'); }

    public function tenant() { return $this->belongsTo(Tenant::class, 'tenant_id'); }
}
