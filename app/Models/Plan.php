<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    public const INTERVALS = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12];
    public const LIMITS = ['properties' => 'Properties', 'rooms' => 'Rooms', 'users' => 'Users', 'employees' => 'Employees', 'reservations_month' => 'Reservations per month', 'messages_month' => 'Messages per month', 'storage_mb' => 'Storage (MB)'];

    protected $guarded = ['id'];

    protected function casts(): array { return ['prices' => 'array', 'limits' => 'array', 'features' => 'array', 'is_public' => 'boolean', 'is_active' => 'boolean']; }

    public function price(string $currency, string $interval): ?string { return $this->prices[$currency][$interval] ?? null; }
}
