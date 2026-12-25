<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Support\Tenancy;
use Illuminate\Validation\Rule;

abstract class Controller
{
    protected function ok(string $msg, ?string $to = null) { return ($to ? redirect($to) : back())->with('ok', __($msg)); }

    /** The property chosen in the top bar; always one the user may see. */
    protected function property(): Property
    {
        return Property::where('is_active', true)->find(session('property_id')) ?? Property::where('is_active', true)->orderBy('id')->first() ?? abort(redirect()->route('app.resource', 'properties')->with('error', 'Add a property first.'));
    }

    /** Validates that an id exists inside the current tenant and the user's properties. */
    protected function mine(string $model, bool $nullable = false): array
    {
        return [$nullable ? 'nullable' : 'required', 'integer', function ($a, $v, $fail) use ($model) { if (! $model::whereKey($v)->exists()) $fail('Choose a valid option.'); }];
    }

    protected function currencyRule(): array { return ['required', Rule::in(Tenancy::current()->tenant()->currencies())]; }

    protected const MONEY = ['required', 'money', 'numeric', 'min:0', 'max:99999999999', 'decimal:0,4'];
    protected const MONEY_ABOVE_ZERO = ['required', 'money', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,4'];
}
