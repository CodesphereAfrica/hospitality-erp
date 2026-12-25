<?php

namespace App\Models;

class Expense extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['spent_on' => 'date:Y-m-d'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function account() { return $this->belongsTo(Account::class); }

    public function supplier() { return $this->belongsTo(Supplier::class); }

    public function bankAccount() { return $this->belongsTo(BankAccount::class); }
}
