<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\Tenancy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Carries only a tenant id; the tenant context exists for the life of handle() and no longer. */
abstract class TenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public int $tenantId) {}

    public function backoff(): array { return [30, 120, 600, 3600]; }

    public function handle(): void
    {
        Tenancy::current()->run(Tenant::findOrFail($this->tenantId), fn () => $this->process());
    }

    abstract protected function process(): void;
}
