<?php

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/** Reads "1,250,000" as a number everywhere, and fills empty number boxes the same way the forms show them. */
class NumberValidator extends Validator
{
    /** Never guessed: links to other records, stars, and sign-in codes. */
    private const SKIP = '/(_id|rating|code|pin)$/';

    public function __construct($translator, array $data, array $rules, array $messages = [], array $attributes = [])
    {
        parent::__construct($translator, $data, $rules, $messages, $attributes);
        $web = request()->route() && ! request()->is('api/*') && ! request()->isJson();
        foreach ($this->rules as $k => $list) {
            if (! array_intersect(['numeric', 'integer'], array_filter($list, 'is_string')) || ! Arr::has($this->data, $k)) continue;
            $v = Numbers::clean(Arr::get($this->data, $k));
            if ($web && ($v === null || $v === '') && ! preg_match(self::SKIP, $k)) $v = Numbers::blank($list) ?? $v;
            Arr::set($this->data, $k, $v);
        }
    }

    /** Markers read by Numbers::blank(); they check nothing themselves. */
    public function validateTyped(): bool { return true; }
    public function validateBlank(): bool { return true; }
    public function validateMoney(): bool { return true; }
}
