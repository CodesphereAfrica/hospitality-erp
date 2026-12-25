<?php

namespace App\Models;

class RatePlan extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_public' => 'boolean', 'is_refundable' => 'boolean'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function company() { return $this->belongsTo(Company::class); }
}
