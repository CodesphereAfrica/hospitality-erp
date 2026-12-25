<?php

namespace App\Models;

class RefundRequest extends TenantModel
{
    public const AUDITED = true;

    public function payment() { return $this->belongsTo(Payment::class); }
}
