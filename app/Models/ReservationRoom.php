<?php

namespace App\Models;

class ReservationRoom extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['arrival' => 'date:Y-m-d', 'departure' => 'date:Y-m-d', 'nightly' => 'array'];
    }

    public function reservation() { return $this->belongsTo(Reservation::class); }

    public function property() { return $this->belongsTo(Property::class); }

    public function roomType() { return $this->belongsTo(RoomType::class); }

    public function room() { return $this->belongsTo(Room::class); }

    public function stays() { return $this->hasMany(Stay::class); }
}
