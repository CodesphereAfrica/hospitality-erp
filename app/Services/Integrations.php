<?php

namespace App\Services;

use App\Models\Integration;
use App\Models\IntegrationLog;
use App\Services\Fiscal\RwandaVsdcAdapter;
use App\Services\Messaging\MessageSender;
use App\Services\Payments\GatewayFactory;

class Integrations
{
    /** Only providers with a working adapter are listed. Fields starting with * are secret. */
    public const CATALOG = [
        'mtn_momo' => ['category' => 'payments', 'name' => 'MTN Mobile Money', 'fields' => ['base_url' => 'API address', 'environment' => 'Target environment (sandbox, mtnrwanda)', 'api_user' => 'API user', '*api_key' => 'API key', '*subscription_key' => 'Subscription key'], 'defaults' => ['base_url' => 'https://sandbox.momodeveloper.mtn.com', 'environment' => 'sandbox']],
        'airtel_money' => ['category' => 'payments', 'name' => 'Airtel Money', 'fields' => ['base_url' => 'API address', 'country' => 'Country code', 'client_id' => 'Client ID', '*client_secret' => 'Client secret'], 'defaults' => ['base_url' => 'https://openapiuat.airtel.africa', 'country' => 'RW']],
        'flutterwave' => ['category' => 'payments', 'name' => 'Flutterwave (cards and mobile money)', 'fields' => ['*secret_key' => 'Secret key', '*webhook_hash' => 'Webhook secret hash'], 'defaults' => []],
        'stripe' => ['category' => 'payments', 'name' => 'Stripe (cards)', 'fields' => ['*secret_key' => 'Secret key', '*webhook_secret' => 'Webhook signing secret'], 'defaults' => []],
        'smtp' => ['category' => 'messaging', 'name' => 'Email (your own SMTP server)', 'fields' => ['host' => 'Server', 'port' => 'Port', 'username' => 'Username', '*password' => 'Password', 'from_address' => 'From address', 'from_name' => 'From name'], 'defaults' => ['port' => '587']],
        'africastalking' => ['category' => 'messaging', 'name' => "SMS (Africa's Talking)", 'fields' => ['username' => 'Username', '*api_key' => 'API key', 'sender' => 'Sender ID (optional)'], 'defaults' => []],
        'whatsapp_cloud' => ['category' => 'messaging', 'name' => 'WhatsApp Business (Meta Cloud API)', 'fields' => ['phone_number_id' => 'Phone number ID', '*access_token' => 'Access token', 'template' => 'Approved template with one text variable', 'template_language' => 'Template language'], 'defaults' => ['template_language' => 'en']],
        'rra_vsdc' => ['category' => 'fiscal', 'name' => 'RRA EBM (VSDC)', 'country' => 'RW', 'fields' => ['base_url' => 'VSDC address', 'tin' => 'TIN', 'branch_id' => 'Branch ID', 'device_serial' => 'Device serial number', 'item_class' => 'Default item classification code'], 'defaults' => ['branch_id' => '00']],
    ];

    public function save(string $provider, array $input, bool $active): Integration
    {
        $def = self::CATALOG[$provider] ?? throw new DomainException('Unknown integration.');
        $i = Integration::firstOrNew(['provider' => $provider], ['category' => $def['category']]);
        $c = $i->credentials ?? $def['defaults'];
        foreach ($def['fields'] as $f => $label) {
            $secret = str_starts_with($f, '*');
            $k = ltrim($f, '*');
            if ($secret && blank($input[$k] ?? null)) continue; // blank keeps the stored secret
            $c[$k] = trim((string) ($input[$k] ?? ''));
        }
        foreach (['base_url'] as $k) if (! empty($c[$k])) $this->assertSafeUrl($c[$k], $provider);
        $i->fill(['credentials' => $c, 'is_active' => $active, 'status' => 'untested', 'last_error' => null])->save();
        return $i;
    }

    /** Stops a tenant pointing the server at internal addresses. The VSDC may sit on a private network, so it is allowed by configuration. */
    public function assertSafeUrl(string $url, string $provider): void
    {
        $p = parse_url($url);
        if (! in_array($p['scheme'] ?? '', ['https', 'http'], true) || empty($p['host'])) throw new DomainException('Enter a full web address.');
        if ($provider === 'rra_vsdc' && in_array($p['host'], config('erp.vsdc_private_hosts'), true)) return;
        if ($p['scheme'] !== 'https') throw new DomainException('The address must start with https://.');
        foreach (gethostbynamel($p['host']) ?: [] as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new DomainException('That address points to a private network.');
        }
    }

    public function test(Integration $i): bool
    {
        try {
            match ($i->category) {
                'payments' => app(GatewayFactory::class)->make($i->provider, $i->credentials)->ping(),
                'fiscal' => (new RwandaVsdcAdapter($i->credentials))->ping(),
                'messaging' => app(MessageSender::class)->ping($i),
            };
            $i->update(['status' => 'connected', 'tested_at' => now(), 'last_error' => null]);
            $ok = true;
        } catch (\Throwable $e) {
            $i->update(['status' => 'failed', 'tested_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            $ok = false;
        }
        IntegrationLog::create(['provider' => $i->provider, 'action' => 'test connection', 'ok' => $ok, 'summary' => $i->last_error]);
        return $ok;
    }
}
