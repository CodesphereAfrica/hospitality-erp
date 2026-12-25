<?php

namespace App\Models;

class PosOrderItem extends TenantModel
{

    public function posOrder() { return $this->belongsTo(PosOrder::class); }

    public function menuItem() { return $this->belongsTo(MenuItem::class); }
}
