<?php

namespace App\Models;

use Illuminate\Support\Str;

class Room extends TenantModel
{
    public const PROPERTY_COLUMN = 'property_id';
    public const AUDITED = true;
    public const STATUSES = ['ready', 'occupied', 'checkout', 'dirty', 'cleaning', 'inspection', 'maintenance'];

    protected $hidden = ['qr_token'];

    protected function casts(): array { return ['is_active' => 'boolean', 'is_accessible' => 'boolean']; }

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $r) => $r->qr_token ??= Str::random(40));
    }

    public function property() { return $this->belongsTo(Property::class); }
    public function building() { return $this->belongsTo(Building::class); }
    public function roomType() { return $this->belongsTo(RoomType::class); }
    public function stays() { return $this->hasMany(Stay::class); }
    public function activeStay() { return $this->hasOne(Stay::class)->where('status', 'active'); }
    public function blocks() { return $this->hasMany(RoomBlock::class); }
}
