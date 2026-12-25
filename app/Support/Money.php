<?php

namespace App\Support;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Decimal-safe helpers. Amounts travel as strings and are never converted to float. */
class Money
{
    private static array $decimals = [];

    public static function decimals(string $currency): int
    {
        return self::$decimals[$currency] ??= Currency::query()->where('code', $currency)->value('decimals') ?? 2;
    }

    public static function of(mixed $v): BigDecimal
    {
        if ($v instanceof BigDecimal) return $v;
        if (is_float($v)) $v = rtrim(rtrim(number_format($v, 8, '.', ''), '0'), '.');
        return BigDecimal::of($v === null || $v === '' ? '0' : (string) $v);
    }

    public static function round(mixed $v, string $currency): string
    {
        return (string) self::of($v)->toScale(self::decimals($currency), RoundingMode::HalfUp);
    }

    public static function add(mixed ...$vs): string
    {
        return (string) array_reduce($vs, fn ($c, $v) => $c->plus(self::of($v)), BigDecimal::zero());
    }

    public static function sub(mixed $a, mixed $b): string { return (string) self::of($a)->minus(self::of($b)); }
    public static function mul(mixed $a, mixed $b): string { return (string) self::of($a)->multipliedBy(self::of($b)); }
    public static function div(mixed $a, mixed $b, int $scale = 10): string { return (string) self::of($a)->dividedBy(self::of($b), $scale, RoundingMode::HalfUp); }
    public static function neg(mixed $a): string { return (string) self::of($a)->negated(); }
    public static function pct(mixed $a, mixed $percent): string { return self::div(self::mul($a, $percent), 100); }
    public static function cmp(mixed $a, mixed $b): int { return self::of($a)->compareTo(self::of($b)); }
    public static function isZero(mixed $a): bool { return self::of($a)->isZero(); }
    public static function sum(iterable $rows, string $key): string
    {
        $t = BigDecimal::zero();
        foreach ($rows as $r) $t = $t->plus(self::of(data_get($r, $key)));
        return (string) $t;
    }

    public static function format(mixed $v, string $currency, bool $code = true): string
    {
        $s = Tenancy::current()->check() ? Tenancy::current()->tenant()->settings : [];
        $round = self::round($v, $currency);
        [$int, $dec] = array_pad(explode('.', ltrim($round, '-')), 2, null);
        [$t, $d] = Numbers::seps();
        $int = preg_replace('/\B(?=(\d{3})+(?!\d))/', $t, $int);
        $num = (str_starts_with($round, '-') ? '-' : '').$int.($dec !== null ? $d.$dec : '');
        if (! $code) return $num;
        return ($s['currency_position'] ?? 'before') === 'after' ? "$num $currency" : "$currency $num";
    }
}
