<?php

namespace App\Models;

class RoomNight extends TenantModel
{

    protected function casts(): array
    {
        return ['night' => 'date:Y-m-d'];
    }

    public function room() { return $this->belongsTo(Room::class); }
}
