<?php

namespace App\Models;

class Account extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function lines() { return $this->hasMany(JournalLine::class); }
}
