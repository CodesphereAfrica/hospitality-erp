<?php

namespace App\Models;

class Building extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    public function property() { return $this->belongsTo(Property::class); }

    public function rooms() { return $this->hasMany(Room::class); }
}
