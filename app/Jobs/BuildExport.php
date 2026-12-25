<?php

namespace App\Jobs;

use App\Models\ExportJob;
use App\Models\Membership;
use App\Services\ExportService;
use App\Support\Tenancy;

class BuildExport extends TenantJob
{
    public int $tries = 2;
    public int $timeout = 600;

    public function __construct(int $tenantId, public int $exportId) { parent::__construct($tenantId); }

    protected function process(): void
    {
        $j = ExportJob::findOrFail($this->exportId);
        // Run with the requester's own property limits, not with full access.
        $m = Membership::where(['user_id' => $j->user_id, 'is_active' => true])->firstOrFail();
        Tenancy::current()->set(Tenancy::current()->tenant(), $m);
        try { app(ExportService::class)->write($j); } catch (\Throwable $e) { $j->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]); throw $e; }
    }
}
