<?php

namespace App\Models;

class Employee extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;
    protected $hidden = ['national_id', 'bank_account_number'];

    protected function casts(): array
    {
        return ['national_id' => 'encrypted', 'bank_account_number' => 'encrypted', 'hired_on' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d'];
    }

    public function property() { return $this->belongsTo(Property::class); }

    public function department() { return $this->belongsTo(Department::class); }

    public function user() { return $this->belongsTo(User::class, 'user_id'); }

    public function payslips() { return $this->hasMany(Payslip::class); }
}
