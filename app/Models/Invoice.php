<?php

namespace App\Models;

class Invoice extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['lines' => 'array', 'taxes' => 'array', 'issued_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function folio() { return $this->belongsTo(Folio::class); }

    public function original() { return $this->belongsTo(Invoice::class, 'original_invoice_id'); }

    public function creditNotes() { return $this->hasMany(Invoice::class, 'original_invoice_id'); }
}
