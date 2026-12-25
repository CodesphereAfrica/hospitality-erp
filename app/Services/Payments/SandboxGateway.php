<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Development only: a pretend checkout page so the whole flow can be tried without a provider account. */
class SandboxGateway implements PaymentGateway
{
    public function __construct(private array $c = []) {}

    public function start(string $reference, string $amount, string $currency, array $meta): array
    {
        Cache::put("sandbox:$reference", ['status' => 'pending', 'amount' => $amount, 'currency' => $currency, 'return_url' => $meta['return_url']], now()->addDay());
        return ['ok' => true, 'url' => route('sandbox.pay', $reference), 'provider_ref' => "SBX-$reference"];
    }

    public function verify(string $reference, ?string $providerRef, string $currency): array
    {
        $s = Cache::get("sandbox:$reference");
        return $s ? ['status' => $s['status'], 'amount' => $s['amount'], 'currency' => $s['currency'], 'provider_ref' => $providerRef] : ['status' => 'pending'];
    }

    public function webhook(Request $r): ?array { return $r->input('reference') ? [$r->input('reference'), $r->input('reference')] : null; }
    public function ping(): void {}
}
