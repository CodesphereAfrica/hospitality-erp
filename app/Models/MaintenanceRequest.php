<?php

namespace App\Models;

class MaintenanceRequest extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function room() { return $this->belongsTo(Room::class); }

    public function asset() { return $this->belongsTo(Asset::class); }

    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
}
