<?php

namespace App\Models;

class PayrollRun extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public function payslips() { return $this->hasMany(Payslip::class); }
}
