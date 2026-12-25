<?php

namespace App\Models;

class BankAccount extends TenantModel
{
    public const AUDITED = true;
    protected $hidden = ['bank_account_number'];

    protected function casts(): array
    {
        return ['bank_account_number' => 'encrypted', 'is_active' => 'boolean'];
    }

    public function account() { return $this->belongsTo(Account::class); }

    public function bankLines() { return $this->hasMany(BankLine::class); }
}
