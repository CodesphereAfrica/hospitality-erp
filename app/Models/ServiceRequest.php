<?php

namespace App\Models;

class ServiceRequest extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function room() { return $this->belongsTo(Room::class); }

    public function stay() { return $this->belongsTo(Stay::class); }

    public function guestSession() { return $this->belongsTo(GuestSession::class); }

    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
}
