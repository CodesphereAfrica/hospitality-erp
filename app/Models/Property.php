<?php

namespace App\Models;

use Carbon\CarbonImmutable;

class Property extends TenantModel
{
    public const PROPERTY_COLUMN = 'id';
    public const AUDITED = true;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'website_enabled' => 'boolean', 'inspection_required' => 'boolean', 'wifi_password' => 'encrypted'];
    }

    public function rooms() { return $this->hasMany(Room::class); }
    public function roomTypes() { return $this->hasMany(RoomType::class); }
    public function ratePlans() { return $this->hasMany(RatePlan::class); }
    public function outlets() { return $this->hasMany(Outlet::class); }

    public function today(): CarbonImmutable { return CarbonImmutable::now($this->timezone)->startOfDay()->shiftTimezone('UTC'); }

    /** A local wall-clock time at this property, as a UTC instant. */
    public function at(string|\DateTimeInterface $date, string $time): CarbonImmutable
    {
        $d = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : $date;
        return CarbonImmutable::parse("$d $time", $this->timezone)->utc();
    }
}
