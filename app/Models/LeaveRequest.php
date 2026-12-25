<?php

namespace App\Models;

class LeaveRequest extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function employee() { return $this->belongsTo(Employee::class); }
}
