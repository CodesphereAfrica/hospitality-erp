<?php

namespace App\Models;

class Asset extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['purchased_on' => 'date:Y-m-d', 'warranty_until' => 'date:Y-m-d', 'next_service_on' => 'date:Y-m-d', 'depreciated_to' => 'date:Y-m-d', 'is_active' => 'boolean'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function room() { return $this->belongsTo(Room::class); }

    public function supplier() { return $this->belongsTo(Supplier::class); }
}
