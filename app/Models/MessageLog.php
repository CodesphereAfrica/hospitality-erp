<?php

namespace App\Models;

class MessageLog extends TenantModel
{

    protected function casts(): array
    {
        return ['send_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function guest() { return $this->belongsTo(Guest::class); }

    public function reservation() { return $this->belongsTo(Reservation::class); }

    public function automation() { return $this->belongsTo(Automation::class); }
}
