<?php

namespace App\Models;

class RoomType extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'is_active' => 'boolean'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function rooms() { return $this->hasMany(Room::class); }
}
