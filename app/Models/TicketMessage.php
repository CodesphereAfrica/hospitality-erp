<?php

namespace App\Models;

class TicketMessage extends TenantModel
{

    public function supportTicket() { return $this->belongsTo(SupportTicket::class); }
}
