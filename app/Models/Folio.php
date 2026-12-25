<?php

namespace App\Models;

use App\Support\Money;

class Folio extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    public function property() { return $this->belongsTo(Property::class); }
    public function reservation() { return $this->belongsTo(Reservation::class); }
    public function guest() { return $this->belongsTo(Guest::class); }
    public function company() { return $this->belongsTo(Company::class); }
    public function lines() { return $this->hasMany(FolioLine::class); }
    public function payments() { return $this->hasMany(Payment::class); }
    public function invoices() { return $this->hasMany(Invoice::class); }

    public function stays() { return $this->hasMany(Stay::class); }

    public function charges(): string { return Money::round($this->lines()->sum('gross'), $this->currency); }

    public function paid(): string
    {
        return Money::round(Money::sub($this->payments()->where('kind', '!=', 'refund')->sum('folio_amount'), $this->payments()->where('kind', 'refund')->sum('folio_amount')), $this->currency);
    }

    public function balance(): string { return Money::round(Money::sub($this->charges(), $this->paid()), $this->currency); }
}
