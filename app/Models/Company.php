<?php

namespace App\Models;

class Company extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function reservations() { return $this->hasMany(Reservation::class); }
}
