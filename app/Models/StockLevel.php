<?php

namespace App\Models;

class StockLevel extends TenantModel
{

    public function inventoryItem() { return $this->belongsTo(InventoryItem::class); }

    public function warehouse() { return $this->belongsTo(Warehouse::class); }
}
