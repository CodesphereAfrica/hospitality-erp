<?php

namespace App\Models;

class ExchangeRate extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['effective_on' => 'date:Y-m-d'];
    }
}
