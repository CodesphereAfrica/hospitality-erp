<?php

namespace App\Services;

use App\Models\ExchangeRate;
use App\Support\Money;
use App\Support\Tenancy;

class FxService
{
    /** Rate that turns 1 $from into $to on $date: direct, inverse, or crossed through the base currency. */
    public function rate(string $from, string $to, ?string $date = null): string
    {
        if ($from === $to) return '1';
        $date ??= now()->toDateString();
        if ($r = $this->lookup($from, $to, $date)) return $r;
        $base = Tenancy::current()->tenant()->currency;
        if ($from !== $base && $to !== $base && ($a = $this->lookup($from, $base, $date)) && ($b = $this->lookup($base, $to, $date))) {
            return Money::mul($a, $b);
        }
        throw new DomainException("No exchange rate from $from to $to on or before $date. Add one under Exchange rates.");
    }

    private function lookup(string $from, string $to, string $date): ?string
    {
        $get = fn ($f, $t) => ExchangeRate::where(['from_currency' => $f, 'to_currency' => $t])->where('effective_on', '<=', $date)->orderByDesc('effective_on')->orderByDesc('id')->first();
        $d = $get($from, $to);
        $i = $get($to, $from);
        if ($d && (! $i || $d->effective_on >= $i->effective_on)) return $d->rate;
        return $i ? Money::div(1, $i->rate, 16) : null;
    }

    public function convert(mixed $amount, string $from, string $to, ?string $date = null, ?string $rate = null): string
    {
        return Money::round(Money::mul($amount, $rate ?? $this->rate($from, $to, $date)), $to);
    }

    public function toBase(mixed $amount, string $from, ?string $date = null): array
    {
        $base = Tenancy::current()->tenant()->currency;
        $rate = $this->rate($from, $base, $date);
        return [$this->convert($amount, $from, $base, rate: $rate), $rate];
    }
}
