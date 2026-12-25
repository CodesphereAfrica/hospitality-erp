<?php

namespace App\Models;

class Invitation extends TenantModel
{
    public const AUDITED = true;
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['property_ids' => 'array', 'expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    public function role() { return $this->belongsTo(Role::class); }
}
