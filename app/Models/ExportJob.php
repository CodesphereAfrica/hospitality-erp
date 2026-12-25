<?php

namespace App\Models;

class ExportJob extends TenantModel
{

    protected function casts(): array
    {
        return ['params' => 'array'];
    }

    public function user() { return $this->belongsTo(User::class, 'user_id'); }
}
