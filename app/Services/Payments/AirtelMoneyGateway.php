<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Airtel Africa Open API: USSD push collection. */
class AirtelMoneyGateway implements PaymentGateway
{
    public function __construct(private array $c) {}

    private function base(): string { return rtrim($this->c['base_url'] ?? 'https://openapiuat.airtel.africa', '/'); }

    private function client(string $currency): PendingRequest
    {
        $t = Http::timeout(20)->post($this->base().'/auth/oauth2/token', ['client_id' => $this->c['client_id'], 'client_secret' => $this->c['client_secret'], 'grant_type' => 'client_credentials'])->throw()->json('access_token');
        return Http::timeout(20)->withToken($t)->withHeaders(['X-Country' => $this->c['country'] ?? 'RW', 'X-Currency' => $currency]);
    }

    private function id(string $reference): string { return str_replace('-', '', $reference); }

    public function start(string $reference, string $amount, string $currency, array $meta): array
    {
        $n = preg_replace('/\D/', '', (string) ($meta['payer'] ?? ''));
        if (strlen($n) < 9) return ['ok' => false, 'error' => 'Enter the full phone number.'];
        $r = $this->client($currency)->post($this->base().'/merchant/v1/payments/', [
            'reference' => substr($meta['description'] ?? 'Payment', 0, 60),
            'subscriber' => ['country' => $this->c['country'] ?? 'RW', 'currency' => $currency, 'msisdn' => substr($n, -9)],
            'transaction' => ['amount' => $amount, 'country' => $this->c['country'] ?? 'RW', 'currency' => $currency, 'id' => $this->id($reference)],
        ]);
        $ok = $r->successful() && $r->json('status.success') === true;
        return ['ok' => $ok, 'provider_ref' => $this->id($reference), 'error' => $ok ? null : ($r->json('status.message') ?? 'Airtel did not accept the request.')];
    }

    public function verify(string $reference, ?string $providerRef, string $currency): array
    {
        $r = $this->client($currency)->get($this->base().'/standard/v1/payments/'.$this->id($reference))->throw()->json('data.transaction');
        return match ($r['status'] ?? 'TIP') {
            'TS' => ['status' => 'succeeded', 'provider_ref' => $r['airtel_money_id'] ?? $providerRef],
            'TF', 'TE' => ['status' => 'failed', 'error' => $r['message'] ?? 'Not approved'],
            default => ['status' => 'pending'],
        };
    }

    public function webhook(Request $r): ?array
    {
        $id = (string) $r->input('transaction.id');
        if (strlen($id) !== 32) return null;
        $uuid = preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $id);
        return [$uuid, $id.':'.$r->input('transaction.status_code')];
    }

    public function ping(): void { $this->client('RWF'); }
}
