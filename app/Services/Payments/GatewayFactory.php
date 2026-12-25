<?php

namespace App\Services\Payments;

use App\Models\Integration;
use App\Services\DomainException;
use App\Services\Integrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class GatewayFactory
{
    public const CLASSES = ['mtn_momo' => MtnMomoGateway::class, 'airtel_money' => AirtelMoneyGateway::class, 'flutterwave' => FlutterwaveGateway::class, 'stripe' => StripeGateway::class, 'sandbox' => SandboxGateway::class];

    public function make(string $provider, array $credentials): PaymentGateway
    {
        $c = self::CLASSES[$provider] ?? throw new DomainException('Unknown payment provider.');
        if ($provider === 'sandbox' && app()->isProduction()) throw new DomainException('The sandbox provider is disabled in production.');
        return new $c($credentials);
    }

    /** A hotel's own provider account: guest money goes straight to the hotel. */
    public function forTenant(string $provider): PaymentGateway
    {
        if ($provider === 'sandbox') return $this->make('sandbox', []);
        $i = Integration::where(['provider' => $provider, 'is_active' => true])->first() ?? throw new DomainException('This payment method is not available.');
        return $this->make($provider, $i->credentials ?? []);
    }

    /** CodeSphere Africa's provider account: subscription money. Never mixed with the tenant accounts. */
    public function forPlatform(string $provider): PaymentGateway
    {
        if ($provider === 'sandbox') return $this->make('sandbox', []);
        $v = DB::table('platform_settings')->where('key', "gateway:$provider")->value('value');
        if (! $v) throw new DomainException('This payment method is not available.');
        return $this->make($provider, json_decode(Crypt::decryptString($v), true));
    }

    public function platformProviders(): array
    {
        $p = DB::table('platform_settings')->where('key', 'like', 'gateway:%')->whereNotNull('value')->pluck('key')->map(fn ($k) => substr($k, 8))->all();
        if (! app()->isProduction()) $p[] = 'sandbox';
        return $p;
    }

    public function tenantProviders(): array
    {
        $p = Integration::where(['category' => 'payments', 'is_active' => true])->pluck('provider')->all();
        if (! app()->isProduction()) $p[] = 'sandbox';
        return array_combine($p, array_map(fn ($x) => Integrations::CATALOG[$x]['name'] ?? 'Test payment (sandbox)', $p));
    }
}
