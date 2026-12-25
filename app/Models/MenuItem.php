<?php

namespace App\Models;

class MenuItem extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_available' => 'boolean'];
    }

    public function outlet() { return $this->belongsTo(Outlet::class); }

    public function ingredients() { return $this->hasMany(MenuIngredient::class); }
}
