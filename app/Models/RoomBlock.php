<?php

namespace App\Models;

class RoomBlock extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'released_at' => 'datetime'];
    }

    public function room() { return $this->belongsTo(Room::class); }
}
