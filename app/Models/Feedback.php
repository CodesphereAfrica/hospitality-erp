<?php

namespace App\Models;

class Feedback extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;
    protected $table = 'feedback';

    public function property() { return $this->belongsTo(Property::class); }

    public function guest() { return $this->belongsTo(Guest::class); }

    public function stay() { return $this->belongsTo(Stay::class); }
}
