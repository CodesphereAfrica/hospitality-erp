<?php

namespace App\Models;

class CashierShift extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function user() { return $this->belongsTo(User::class, 'user_id'); }
}
