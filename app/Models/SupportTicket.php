<?php

namespace App\Models;

class SupportTicket extends TenantModel
{
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['first_response_at' => 'datetime'];
    }

    public function user() { return $this->belongsTo(User::class, 'user_id'); }

    public function tenant() { return $this->belongsTo(Tenant::class, 'tenant_id'); }

    public function messages() { return $this->hasMany(TicketMessage::class); }
}
