<?php

namespace App\Services;

use App\Models\Tax;
use App\Support\Money;
use App\Support\Tenancy;

class TaxService
{
    /**
     * Splits an amount into net + taxes. Parts always add up to the gross exactly.
     * @return array{net:string,tax:string,gross:string,taxes:array}
     */
    public function split(mixed $amount, string $currency, string $kind, ?string $date = null, ?bool $inclusive = null): array
    {
        $inclusive ??= (bool) Tenancy::current()->tenant()->setting('prices_include_tax', true);
        $date ??= now()->toDateString();
        $scope = $kind === 'accommodation' ? 'accommodation' : 'sales';
        $taxes = Tax::where('is_active', true)->whereIn('applies_to', ['all', $scope])
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->orderBy('id')->get();
        $rate = Money::sum($taxes, 'rate');
        $amount = Money::round($amount, $currency);
        $net = $inclusive ? Money::round(Money::div(Money::mul($amount, 100), Money::add(100, $rate)), $currency) : $amount;
        $out = [];
        $left = $inclusive ? Money::sub($amount, $net) : null;
        foreach ($taxes as $i => $t) {
            $v = $inclusive && $i === $taxes->count() - 1 ? Money::round($left, $currency) : Money::round(Money::pct($net, $t->rate), $currency);
            if ($inclusive) $left = Money::sub($left, $v);
            $out[] = ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'rate' => $t->rate, 'fiscal_code' => $t->fiscal_code, 'amount' => $v];
        }
        $tax = Money::round(Money::sum($out, 'amount'), $currency);
        return ['net' => $net, 'tax' => $tax, 'gross' => Money::round(Money::add($net, $tax), $currency), 'taxes' => $out];
    }

    public static function merge(array $lists): array
    {
        $m = [];
        foreach ($lists as $list) foreach ($list ?? [] as $t) {
            $m[$t['code']] ??= array_merge($t, ['amount' => '0']);
            $m[$t['code']]['amount'] = Money::add($m[$t['code']]['amount'], $t['amount']);
        }
        return array_values($m);
    }

    public static function negate(array $taxes): array
    {
        return array_map(fn ($t) => array_merge($t, ['amount' => Money::neg($t['amount'])]), $taxes);
    }
}
