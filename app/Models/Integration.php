<?php

namespace App\Models;

class Integration extends TenantModel
{
    public const AUDITED = true;
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'is_active' => 'boolean', 'tested_at' => 'datetime'];
    }
}
