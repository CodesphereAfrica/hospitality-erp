<?php

namespace App\Models;

class Payslip extends TenantModel
{

    protected function casts(): array
    {
        return ['breakdown' => 'array'];
    }

    public function payrollRun() { return $this->belongsTo(PayrollRun::class); }

    public function employee() { return $this->belongsTo(Employee::class); }
}
