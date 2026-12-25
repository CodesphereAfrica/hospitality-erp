<?php

namespace App\Models;

class PosOrder extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['taxes' => 'array'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function outlet() { return $this->belongsTo(Outlet::class); }

    public function stay() { return $this->belongsTo(Stay::class); }

    public function guestSession() { return $this->belongsTo(GuestSession::class); }

    public function payment() { return $this->belongsTo(Payment::class); }

    public function items() { return $this->hasMany(PosOrderItem::class); }
}
