<?php

namespace App\Models;

class FiscalDocument extends TenantModel
{

    protected function casts(): array
    {
        return ['request' => 'array', 'response' => 'array', 'accepted_at' => 'datetime', 'next_attempt_at' => 'datetime'];
    }

    public function invoice() { return $this->belongsTo(Invoice::class); }
}
