<?php

namespace App\Models;

class Guest extends TenantModel
{
    public const AUDITED = true;

    protected $hidden = ['id_number'];

    protected function casts(): array
    {
        return ['id_number' => 'encrypted', 'date_of_birth' => 'date:Y-m-d', 'marketing_consent' => 'boolean', 'messaging_opt_out' => 'boolean', 'anonymized_at' => 'datetime'];
    }

    public function getNameAttribute(): string { return trim("$this->first_name $this->last_name"); }
    public function company() { return $this->belongsTo(Company::class); }
    public function reservations() { return $this->hasMany(Reservation::class); }
    public function stays() { return $this->hasMany(Stay::class); }
    public function loyalty() { return $this->hasMany(LoyaltyTransaction::class); }
    public function messages() { return $this->hasMany(MessageLog::class); }
    public function feedback() { return $this->hasMany(Feedback::class); }
}
