<?php

namespace App\Support;

use App\Models\Membership;
use App\Models\Tenant;
use RuntimeException;

/**
 * Holds the tenant for the current request, job or command.
 * Every tenant-owned query reads it; with no tenant set, queries throw instead of returning everything.
 */
class Tenancy
{
    private ?Tenant $tenant = null;
    private ?Membership $membership = null;
    private bool $bypass = false;
    private ?array $focus = null;

    public static function current(): self { return app(self::class); }

    public function set(?Tenant $tenant, ?Membership $membership = null): void
    {
        $this->tenant = $tenant;
        $this->membership = $membership;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new RuntimeException('No tenant context: refusing to touch tenant data.');
    }

    public function check(): bool { return $this->tenant !== null; }
    public function id(): int { return $this->tenant()->id; }
    public function membership(): ?Membership { return $this->membership; }
    public function bypassed(): bool { return $this->bypass; }

    /** null = every property in the organization; an array = only these. */
    public function propertyIds(): ?array
    {
        $ids = $this->membership?->property_ids;
        $ids = $ids ? array_map('intval', $ids) : null;
        if ($this->focus === null) return $ids;
        // Focus can only narrow what a person may see. Nothing in common means nothing, never everything.
        return array_values($ids ? array_intersect($this->focus, $ids) : $this->focus) ?: [0];
    }

    /** Run $fn as if only these properties existed. */
    public function focus(array $ids, callable $fn): mixed
    {
        $old = $this->focus;
        $this->focus = array_map('intval', $ids);
        try { return $fn(); } finally { $this->focus = $old; }
    }

    public function run(Tenant $tenant, callable $fn): mixed
    {
        [$t, $m] = [$this->tenant, $this->membership];
        $this->set($tenant);
        try { return $fn($tenant); } finally { $this->set($t, $m); }
    }

    /** Platform administration and authentication only. */
    public function unscoped(callable $fn): mixed
    {
        $old = $this->bypass;
        $this->bypass = true;
        try { return $fn(); } finally { $this->bypass = $old; }
    }
}
