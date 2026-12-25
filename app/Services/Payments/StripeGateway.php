<?php

namespace App\Services\Payments;

use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Stripe Checkout, for organizations in countries Stripe serves. */
class StripeGateway implements PaymentGateway
{
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    public function __construct(private array $c) {}

    private function http() { return Http::timeout(20)->withToken($this->c['secret_key'])->baseUrl('https://api.stripe.com/v1')->asForm(); }
    private function shift(string $currency): int { return in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2; }

    public function start(string $reference, string $amount, string $currency, array $meta): array
    {
        $r = $this->http()->withHeaders(['Idempotency-Key' => $reference])->post('/checkout/sessions', array_filter([
            'mode' => 'payment', 'client_reference_id' => $reference, 'success_url' => $meta['return_url'], 'cancel_url' => $meta['return_url'], 'customer_email' => $meta['email'] ?? null,
            'line_items[0][quantity]' => 1, 'line_items[0][price_data][currency]' => strtolower($currency), 'line_items[0][price_data][product_data][name]' => $meta['description'] ?? 'Payment',
            'line_items[0][price_data][unit_amount]' => (string) BigDecimal::of($amount)->withPointMovedRight($this->shift($currency))->toBigInteger(),
        ]));
        return ['ok' => $r->successful(), 'url' => $r->json('url'), 'provider_ref' => $r->json('id'), 'error' => $r->json('error.message')];
    }

    public function verify(string $reference, ?string $providerRef, string $currency): array
    {
        $s = $this->http()->get("/checkout/sessions/$providerRef")->throw()->json();
        if (($s['client_reference_id'] ?? null) !== $reference) return ['status' => 'failed', 'error' => 'Reference mismatch'];
        if (($s['payment_status'] ?? '') === 'paid') return ['status' => 'succeeded', 'amount' => (string) BigDecimal::of($s['amount_total'])->withPointMovedLeft($this->shift($currency)), 'currency' => strtoupper($s['currency']), 'provider_ref' => $s['payment_intent'] ?? $s['id']];
        return ['status' => ($s['status'] ?? '') === 'expired' ? 'failed' : 'pending'];
    }

    public function webhook(Request $r): ?array
    {
        $secret = (string) ($this->c['webhook_secret'] ?? '');
        parse_str(str_replace(',', '&', (string) $r->header('Stripe-Signature')), $p);
        if ($secret === '' || empty($p['t']) || empty($p['v1']) || abs(time() - (int) $p['t']) > 300) return null;
        if (! hash_equals(hash_hmac('sha256', $p['t'].'.'.$r->getContent(), $secret), $p['v1'])) return null;
        return [(string) $r->input('data.object.client_reference_id'), (string) $r->input('id')];
    }

    public function ping(): void { $this->http()->get('/balance')->throw(); }
}
