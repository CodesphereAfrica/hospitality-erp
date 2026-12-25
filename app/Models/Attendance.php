<?php

namespace App\Models;

class Attendance extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d'];
    }

    public function employee() { return $this->belongsTo(Employee::class); }
}
