<?php

namespace App\Models;

class LostItem extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['found_on' => 'date:Y-m-d'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function room() { return $this->belongsTo(Room::class); }
}
