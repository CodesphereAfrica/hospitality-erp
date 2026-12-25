<?php

namespace App\Models;

class IntegrationLog extends TenantModel
{

    protected function casts(): array
    {
        return ['ok' => 'boolean'];
    }
}
