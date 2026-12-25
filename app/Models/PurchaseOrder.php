<?php

namespace App\Models;

class PurchaseOrder extends TenantModel
{
    public const AUDITED = true;

    public function supplier() { return $this->belongsTo(Supplier::class); }

    public function warehouse() { return $this->belongsTo(Warehouse::class); }

    public function lines() { return $this->hasMany(PurchaseOrderLine::class); }
}
