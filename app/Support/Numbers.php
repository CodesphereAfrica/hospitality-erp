<?php

namespace App\Support;

/** Number and money entry: how it is shown while typing, how it is read back, and what an empty box means. */
class Numbers
{
    /** @return array{0:string,1:string} thousands and decimal separator of this company */
    public static function seps(): array
    {
        $s = Tenancy::current()->check() ? Tenancy::current()->tenant()->settings : [];
        $t = ($s['thousands_sep'] ?? ',') ?: ',';
        $d = ($s['decimal_sep'] ?? '.') ?: '.';
        return [$t, $d === $t ? ($t === '.' ? ',' : '.') : $d];
    }

    /** "1,250,000" becomes "1250000". Anything unclear is left as typed, so validation can refuse it. */
    public static function clean(mixed $v): mixed
    {
        if (! is_string($v)) return $v;
        $x = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $v) ?? $v;
        [$t] = self::seps();
        if ($t === '.') return $x; // "1.500" could mean two things; the page already sends plain numbers
        return preg_match('/^-?\d{1,3}('.preg_quote($t, '/').'\d{3})+(\.\d+)?$/', $x) ? str_replace($t, '', $x) : $x;
    }

    /** A plain number as it appears in a money box: "1250000.0000" becomes "1,250,000". */
    public static function show(mixed $v): string
    {
        if (! is_numeric($v)) return (string) $v;
        [$t, $d] = self::seps();
        [$int, $dec] = array_pad(explode('.', is_float($v) ? (string) Money::of($v) : (string) $v), 2, '');
        $dec = rtrim($dec, '0');
        return preg_replace('/\B(?=(\d{3})+(?!\d))/', $t, $int).($dec === '' ? '' : $d.str_pad($dec, 2, '0'));
    }

    /**
     * What an empty box is saved as. A rule "blank:30" says it outright; otherwise it is worked out from the other rules: 0 where zero is allowed, otherwise the smallest whole
     * number that makes sense (1 person, 1 night). Null means "do not guess": optional fields, where empty has its own meaning
     * such as "no limit", and fields marked "typed", where a guessed value would do harm (a stock count, the cash in a drawer).
     */
    public static function blank(string|array $rules): ?string
    {
        $rules = array_filter(is_array($rules) ? $rules : explode('|', $rules), 'is_string');
        if (! in_array('required', $rules, true) || in_array('typed', $rules, true) || ! array_intersect(['numeric', 'integer'], $rules)) return null;
        foreach ($rules as $r) if (str_starts_with($r, 'blank:')) return substr($r, 6);
        foreach ($rules as $r) {
            [$n, $p] = array_pad(explode(':', $r, 2), 2, '');
            $p = explode(',', $p)[0];
            if (in_array($n, ['min', 'between'], true) && (float) $p > 0) return (string) (int) ceil((float) $p);
            if ($n === 'gt' && ! in_array('money', $rules, true) || ($n === 'not_in' && $p === '0')) return '1';
        }
        return '0';
    }
}
