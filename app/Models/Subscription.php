<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['trial_ends_at' => 'datetime', 'period_start' => 'datetime', 'period_end' => 'datetime', 'grace_ends_at' => 'datetime', 'cancel_at_period_end' => 'boolean', 'overrides' => 'array'];
    }

    public function tenant() { return $this->belongsTo(Tenant::class); }
    public function plan() { return $this->belongsTo(Plan::class); }
    public function nextPlan() { return $this->belongsTo(Plan::class, 'next_plan_id'); }
    public function invoices() { return $this->hasMany(SubscriptionInvoice::class); }

    /** Full access while trialing, active, or inside the grace period; otherwise records are read-only. */
    public function allowsWrites(): bool
    {
        return match ($this->status) {
            'trial' => $this->trial_ends_at?->isFuture() ?? false,
            'active' => true,
            'past_due' => $this->grace_ends_at?->isFuture() ?? false,
            default => false,
        };
    }

    public function limit(string $key): ?int
    {
        $l = array_merge($this->plan->limits ?? [], $this->overrides['limits'] ?? []);
        return isset($l[$key]) ? (int) $l[$key] : null;
    }

    public function hasFeature(string $f): bool
    {
        return in_array($f, array_merge($this->plan->features ?? [], $this->overrides['features'] ?? []), true);
    }
}
