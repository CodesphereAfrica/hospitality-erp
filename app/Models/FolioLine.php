<?php

namespace App\Models;

class FolioLine extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['taxes' => 'array', 'service_date' => 'date:Y-m-d'];
    }

    public function folio() { return $this->belongsTo(Folio::class); }
}
