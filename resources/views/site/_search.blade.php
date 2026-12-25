<form method="get" class="card grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_6rem_6rem_7rem_8rem_auto] lg:items-end">
    <x-field name="arrival" :label="__('Arrival')" type="date" :value="$q['arrival']" :min="$p->today()->toDateString()" required /><x-field name="departure" :label="__('Departure')" type="date" :value="$q['departure']" required />
    <x-field name="adults" :label="__('Adults')" type="number" min="1" max="10" :value="$q['adults']" required /><x-field name="children" :label="__('Children')" type="number" min="0" max="10" :value="$q['children']" />
    <x-field name="currency" :label="__('Currency')" :options="array_combine($c = $t->currencies(), $c)" :value="$q['currency']" /><x-field name="promo" :label="__('Promo code')" :value="$q['promo']" />
    <button class="btn btn-primary">{{ __('Search') }}</button>
</form>
@if ($error)<p role="alert" class="mt-4 rounded-lg bg-badbg px-4 py-3 text-sm text-bad">{{ $error }}</p>@endif
