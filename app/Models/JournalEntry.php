<?php

namespace App\Models;

class JournalEntry extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function folio() { return $this->belongsTo(Folio::class); }

    public function reverses() { return $this->belongsTo(JournalEntry::class, 'reverses_id'); }

    public function poster() { return $this->belongsTo(User::class, 'posted_by'); }

    public function lines() { return $this->hasMany(JournalLine::class); }
}
