<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array { return ['settings' => 'array', 'is_blocked' => 'boolean']; }

    public function subscription() { return $this->hasOne(Subscription::class); }
    public function getSettingsAttribute($v): array { return is_array($v) ? $v : (json_decode($v ?? '[]', true) ?: []); }
    public function setting(string $k, mixed $default = null): mixed { return $this->settings[$k] ?? $default; }
    public function getDisplayNameAttribute(): string { return $this->trading_name ?: $this->name; }

    public function currencies(): array { return array_values(array_unique([$this->currency, ...$this->setting('currencies', [])])); }
}
