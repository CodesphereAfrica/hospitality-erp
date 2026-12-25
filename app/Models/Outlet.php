<?php

namespace App\Models;

class Outlet extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'guest_ordering' => 'boolean'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function warehouse() { return $this->belongsTo(Warehouse::class); }

    public function menuItems() { return $this->hasMany(MenuItem::class); }
}
