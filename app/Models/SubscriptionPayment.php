<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPayment extends Model
{
    protected $guarded = ['id'];

    public function invoice() { return $this->belongsTo(SubscriptionInvoice::class, 'subscription_invoice_id'); }
    public function tenant() { return $this->belongsTo(Tenant::class); }
}
