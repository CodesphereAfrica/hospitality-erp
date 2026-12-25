<?php

namespace App\Models;

class Automation extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_marketing' => 'boolean'];
    }

    public function messageTemplate() { return $this->belongsTo(MessageTemplate::class); }
}
