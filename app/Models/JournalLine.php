<?php

namespace App\Models;

class JournalLine extends TenantModel
{

    public function journalEntry() { return $this->belongsTo(JournalEntry::class); }

    public function account() { return $this->belongsTo(Account::class); }
}
