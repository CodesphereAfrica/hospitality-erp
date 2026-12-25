<?php

namespace App\Models;

class BankLine extends TenantModel
{

    protected function casts(): array
    {
        return ['posted_on' => 'date:Y-m-d'];
    }

    public function bankAccount() { return $this->belongsTo(BankAccount::class); }

    public function journalLine() { return $this->belongsTo(JournalLine::class); }
}
