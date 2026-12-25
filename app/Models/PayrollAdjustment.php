<?php

namespace App\Models;

class PayrollAdjustment extends TenantModel
{
    public const AUDITED = true;

    public function employee() { return $this->belongsTo(Employee::class); }
}
