<?php

namespace App\Models;

class Department extends TenantModel
{
    public const AUDITED = true;

    public function employees() { return $this->hasMany(Employee::class); }
}
