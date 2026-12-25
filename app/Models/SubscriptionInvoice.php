<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionInvoice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array { return ['due_on' => 'date', 'period_start' => 'datetime', 'period_end' => 'datetime', 'paid_at' => 'datetime', 'next_attempt_at' => 'datetime']; }

    public function tenant() { return $this->belongsTo(Tenant::class); }
    public function subscription() { return $this->belongsTo(Subscription::class); }
    public function plan() { return $this->belongsTo(Plan::class); }
    public function payments() { return $this->hasMany(SubscriptionPayment::class); }
}
