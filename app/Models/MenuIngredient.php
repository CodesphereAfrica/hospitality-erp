<?php

namespace App\Models;

class MenuIngredient extends TenantModel
{
    public const AUDITED = true;

    public function menuItem() { return $this->belongsTo(MenuItem::class); }

    public function inventoryItem() { return $this->belongsTo(InventoryItem::class); }
}
