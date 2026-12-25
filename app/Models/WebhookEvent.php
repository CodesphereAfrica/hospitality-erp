<?php

namespace App\Models;

class WebhookEvent extends TenantModel
{

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
