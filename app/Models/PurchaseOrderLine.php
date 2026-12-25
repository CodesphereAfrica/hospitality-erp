<?php

namespace App\Models;

class PurchaseOrderLine extends TenantModel
{

    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }

    public function inventoryItem() { return $this->belongsTo(InventoryItem::class); }
}
