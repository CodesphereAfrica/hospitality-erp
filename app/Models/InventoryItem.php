<?php

namespace App\Models;

class InventoryItem extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function levels() { return $this->hasMany(StockLevel::class); }

    public function moves() { return $this->hasMany(StockMove::class); }
}
