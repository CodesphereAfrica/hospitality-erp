<?php

namespace App\Models;

class Payment extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function folio() { return $this->belongsTo(Folio::class); }

    public function refundOf() { return $this->belongsTo(Payment::class, 'refund_of_id'); }

    public function refunds() { return $this->hasMany(Payment::class, 'refund_of_id'); }
}
