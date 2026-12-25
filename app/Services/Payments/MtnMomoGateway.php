<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** MTN MoMo Collections API: the payer approves a prompt on their phone. */
class MtnMomoGateway implements PaymentGateway
{
    public function __construct(private array $c) {}

    private function base(): string { return rtrim($this->c['base_url'] ?? 'https://sandbox.momodeveloper.mtn.com', '/'); }

    private function client(): PendingRequest
    {
        $t = Http::timeout(20)->withBasicAuth($this->c['api_user'], $this->c['api_key'])->withHeaders(['Ocp-Apim-Subscription-Key' => $this->c['subscription_key']])->post($this->base().'/collection/token/')->throw()->json('access_token');
        return Http::timeout(20)->withToken($t)->withHeaders(['Ocp-Apim-Subscription-Key' => $this->c['subscription_key'], 'X-Target-Environment' => $this->c['environment'] ?? 'sandbox']);
    }

    public function start(string $reference, string $amount, string $currency, array $meta): array
    {
        $msisdn = preg_replace('/\D/', '', (string) ($meta['payer'] ?? ''));
        if (strlen($msisdn) < 10) return ['ok' => false, 'error' => 'Enter the full phone number, with country code.'];
        $r = $this->client()->withHeaders(['X-Reference-Id' => $reference])->post($this->base().'/collection/v1_0/requesttopay', [
            'amount' => $amount, 'currency' => $currency, 'externalId' => $reference, 'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $msisdn],
            'payerMessage' => substr($meta['description'] ?? 'Payment', 0, 80), 'payeeNote' => substr($meta['description'] ?? '', 0, 80),
        ]);
        return ['ok' => $r->status() === 202, 'provider_ref' => $reference, 'error' => $r->status() === 202 ? null : 'MTN did not accept the request ('.$r->status().').'];
    }

    public function verify(string $reference, ?string $providerRef, string $currency): array
    {
        $r = $this->client()->get($this->base()."/collection/v1_0/requesttopay/$reference")->throw()->json();
        return match ($r['status'] ?? 'PENDING') {
            'SUCCESSFUL' => ['status' => 'succeeded', 'amount' => (string) $r['amount'], 'currency' => $r['currency'], 'provider_ref' => $r['financialTransactionId'] ?? $reference],
            'FAILED', 'REJECTED', 'TIMEOUT' => ['status' => 'failed', 'error' => is_array($r['reason'] ?? null) ? json_encode($r['reason']) : ($r['reason'] ?? 'Not approved')],
            default => ['status' => 'pending'],
        };
    }

    /** MTN callbacks are unsigned, so one only prompts a lookup; the lookup decides. */
    public function webhook(Request $r): ?array
    {
        $ref = $r->input('externalId');
        return $ref ? [$ref, $ref.':'.$r->input('status', 'x')] : null;
    }

    public function ping(): void { $this->client(); }
}
