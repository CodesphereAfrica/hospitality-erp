<?php

namespace App\Models;

class GuestSession extends TenantModel
{
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function stay() { return $this->belongsTo(Stay::class); }
}
