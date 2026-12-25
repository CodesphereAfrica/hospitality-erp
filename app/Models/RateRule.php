<?php

namespace App\Models;

class RateRule extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function roomType() { return $this->belongsTo(RoomType::class); }
}
