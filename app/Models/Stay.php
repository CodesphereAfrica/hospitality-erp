<?php

namespace App\Models;

class Stay extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;
    protected $hidden = ['pin'];

    protected function casts(): array
    {
        return ['pin' => 'encrypted', 'checked_in_at' => 'datetime', 'expires_at' => 'datetime', 'checked_out_at' => 'datetime'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function reservation() { return $this->belongsTo(Reservation::class); }

    public function reservationRoom() { return $this->belongsTo(ReservationRoom::class); }

    public function room() { return $this->belongsTo(Room::class); }

    public function guest() { return $this->belongsTo(Guest::class); }

    public function folio() { return $this->belongsTo(Folio::class); }

    public function sessions() { return $this->hasMany(GuestSession::class); }
}
