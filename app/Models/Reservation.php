<?php

namespace App\Models;

use Illuminate\Support\Str;

class Reservation extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;
    /** Statuses that hold inventory. */
    public const LIVE = ['hold', 'tentative', 'confirmed', 'checked_in'];

    protected function casts(): array
    {
        return ['arrival' => 'date:Y-m-d', 'departure' => 'date:Y-m-d', 'hold_expires_at' => 'datetime', 'cancelled_at' => 'datetime', 'policy' => 'array'];
    }

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $r) => $r->public_token ??= Str::random(40));
    }

    public function property() { return $this->belongsTo(Property::class); }
    public function guest() { return $this->belongsTo(Guest::class); }
    public function company() { return $this->belongsTo(Company::class); }
    public function ratePlan() { return $this->belongsTo(RatePlan::class); }
    public function rooms() { return $this->hasMany(ReservationRoom::class); }
    public function folio() { return $this->hasOne(Folio::class); }
    public function stays() { return $this->hasMany(Stay::class); }
    public function getNightsAttribute(): int { return (int) $this->arrival->diffInDays($this->departure); }
}
