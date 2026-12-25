<?php

namespace App\Models;

class Warehouse extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    public function property() { return $this->belongsTo(Property::class); }

    public function levels() { return $this->hasMany(StockLevel::class); }
}
