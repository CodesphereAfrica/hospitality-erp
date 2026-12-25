<?php

namespace App\Services\Fiscal;

use App\Models\Integration;
use App\Support\Tenancy;

class FiscalAdapters
{
    /** country => [integration provider, adapter class] */
    public const MAP = ['RW' => ['rra_vsdc', RwandaVsdcAdapter::class]];

    public function required(): bool { return isset(self::MAP[Tenancy::current()->tenant()->country]); }

    public function active(): ?FiscalAdapter
    {
        [$provider, $class] = self::MAP[Tenancy::current()->tenant()->country] ?? [null, null];
        if (! $provider) return null;
        $i = Integration::where(['provider' => $provider, 'is_active' => true])->first();
        return $i ? new $class($i->credentials ?? []) : null;
    }
}
