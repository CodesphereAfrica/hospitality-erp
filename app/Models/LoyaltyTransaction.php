<?php

namespace App\Models;

class LoyaltyTransaction extends TenantModel
{

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d'];
    }

    public function guest() { return $this->belongsTo(Guest::class); }
}
