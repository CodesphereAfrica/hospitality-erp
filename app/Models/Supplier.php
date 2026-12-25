<?php

namespace App\Models;

class Supplier extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function invoices() { return $this->hasMany(SupplierInvoice::class); }
}
