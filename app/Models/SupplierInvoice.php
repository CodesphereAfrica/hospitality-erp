<?php

namespace App\Models;

class SupplierInvoice extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['invoice_date' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d'];
    }

    public function supplier() { return $this->belongsTo(Supplier::class); }

    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
}
