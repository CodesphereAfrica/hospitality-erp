<?php

namespace App\Models;

class StockMove extends TenantModel
{

    public function inventoryItem() { return $this->belongsTo(InventoryItem::class); }

    public function warehouse() { return $this->belongsTo(Warehouse::class); }
}
