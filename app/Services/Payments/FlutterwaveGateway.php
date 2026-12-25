<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Flutterwave Standard (v3): hosted checkout for cards and mobile money. */
class FlutterwaveGateway implements PaymentGateway
{
    public function __construct(private array $c) {}

    private function http() { return Http::timeout(20)->withToken($this->c['secret_key'])->baseUrl('https://api.flutterwave.com/v3'); }

    public function start(string $reference, string $amount, string $currency, array $meta): array
    {
        $r = $this->http()->post('/payments', ['tx_ref' => $reference, 'amount' => $amount, 'currency' => $currency, 'redirect_url' => $meta['return_url'],
            'customer' => ['email' => $meta['email'] ?: 'guest@example.com', 'name' => $meta['name'] ?? '', 'phonenumber' => $meta['payer'] ?? ''], 'customizations' => ['title' => $meta['description'] ?? 'Payment']]);
        return ['ok' => $r->successful() && $r->json('data.link'), 'url' => $r->json('data.link'), 'error' => $r->successful() ? null : ($r->json('message') ?? 'Flutterwave error')];
    }

    public function verify(string $reference, ?string $providerRef, string $currency): array
    {
        $r = $this->http()->get('/transactions/verify_by_reference', ['tx_ref' => $reference]);
        if ($r->status() === 404 || $r->status() === 400) return ['status' => 'pending'];
        $d = $r->throw()->json('data');
        return match ($d['status'] ?? 'pending') {
            'successful' => ['status' => 'succeeded', 'amount' => (string) $d['amount'], 'currency' => $d['currency'], 'provider_ref' => (string) $d['id']],
            'failed' => ['status' => 'failed', 'error' => $d['processor_response'] ?? 'Declined'],
            default => ['status' => 'pending'],
        };
    }

    public function webhook(Request $r): ?array
    {
        $secret = (string) ($this->c['webhook_hash'] ?? '');
        if ($secret === '' || ! hash_equals($secret, (string) $r->header('verif-hash'))) return null;
        return [(string) $r->input('data.tx_ref'), (string) $r->input('data.id').':'.$r->input('data.status')];
    }

    public function ping(): void { $this->http()->get('/balances')->throw(); }
}
