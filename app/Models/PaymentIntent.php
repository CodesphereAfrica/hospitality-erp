<?php

namespace App\Models;

class PaymentIntent extends TenantModel
{

    public function reservation() { return $this->belongsTo(Reservation::class); }

    public function folio() { return $this->belongsTo(Folio::class); }

    public function payment() { return $this->belongsTo(Payment::class); }
}
