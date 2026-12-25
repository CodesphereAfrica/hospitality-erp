<x-layouts.plain title="Set up your guest house" wide>
    <form method="post" class="grid gap-4 sm:grid-cols-2">@csrf
        <x-field name="organization" label="Guest house or company name" required /><x-field name="property_type" label="Type" :options="\App\Http\Controllers\AuthController::TYPES" />
        <x-field name="country" label="Country" :options="$countries" value="RW" /><x-field name="currency" label="Accounting currency" :options="$currencies->mapWithKeys(fn ($c) => [$c->code => $c->code.' · '.$c->name])" value="RWF" help="Cannot change once transactions are posted." />
        <x-field name="timezone" label="Time zone" :options="array_combine($zones, $zones)" value="Africa/Kigali" class="sm:col-span-2" />
        <x-field name="name" label="Your name" placeholder="e.g. Aline Uwase" required autocomplete="name" /><x-field name="email" label="Your email" type="email" required autocomplete="username" />
        <x-field name="password" label="Password" type="password" required autocomplete="new-password" placeholder="At least 10 characters" help="At least 10 characters, with letters and numbers." /><x-field name="password_confirmation" label="Repeat password" type="password" required autocomplete="new-password" />
        <x-field name="plan" label="Plan" :options="$plans->mapWithKeys(fn ($p) => [$p->code => $p->name.($p->trial_days ? ' ('.$p->trial_days.' days free)' : '')])" :value="request('plan', 'professional')" /><x-field name="interval" label="Billing" :options="['monthly' => 'Monthly', 'quarterly' => 'Every 3 months', 'semiannual' => 'Every 6 months', 'annual' => 'Yearly']" />
        <x-field name="promo" label="Promo code (optional)" />
        <label class="flex items-center gap-2.5 self-end pb-2.5 text-sm"><input type="checkbox" name="terms" value="1" required class="size-4 accent-(--brand)"> I accept the terms of service<x-req /></label>
        <button class="btn btn-primary sm:col-span-2">Create my workspace</button>
    </form>
</x-layouts.plain>
