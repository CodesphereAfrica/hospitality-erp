<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;

interface PaymentGateway
{
    /** @return array{ok:bool,url?:?string,provider_ref?:?string,error?:?string} */
    public function start(string $reference, string $amount, string $currency, array $meta): array;

    /** @return array{status:string,amount?:string,currency?:string,provider_ref?:string,error?:string} status: pending|succeeded|failed */
    public function verify(string $reference, ?string $providerRef, string $currency): array;

    /** Authenticate a callback and return [our reference, event id], or null to reject it. */
    public function webhook(Request $r): ?array;

    /** Cheap authenticated call used by "Test connection". Throws on failure. */
    public function ping(): void;
}
