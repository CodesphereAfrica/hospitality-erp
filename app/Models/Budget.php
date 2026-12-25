<?php

namespace App\Models;

class Budget extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;

    public function account() { return $this->belongsTo(Account::class); }

    public function property() { return $this->belongsTo(Property::class); }
}
