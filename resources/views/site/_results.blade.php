@foreach ($results ?? [] as $x)
    @php $ty = $x['type']; @endphp
    <article class="card mt-4 overflow-hidden md:flex">
        @if ($ty->photo_path)<img src="{{ route('site.photo', [$t->slug, $ty->id]) }}" alt="{{ $ty->name }}" class="h-52 w-full object-cover md:h-auto md:w-72" loading="lazy">@endif
        <div class="flex-1 p-5"><h3 class="text-lg font-semibold">{{ $ty->name }}</h3><p class="mt-1 text-sm text-muted">{{ __('Sleeps') }} {{ $ty->max_occupancy }}@if ($ty->amenities) · {{ $ty->amenities }}@endif</p>@if ($ty->description)<p class="mt-2 max-w-prose text-sm">{{ $ty->description }}</p>@endif
            @if (! $x['offers'])<p class="mt-4 text-sm font-medium text-bad">{{ $x['free'] ? __('Not available for this number of guests or stay.') : __('Sold out for these dates.') }}</p>@endif
            @foreach ($x['offers'] as $o)
                <div class="mt-4 grid grid-cols-[1fr_auto] items-center gap-x-6 gap-y-3 border-t border-line pt-4 sm:grid-cols-[1fr_11rem_auto]">
                    <div><div class="font-medium">{{ $o['plan']->name ?? __('Standard rate') }}</div><div class="text-sm text-muted">{{ $o['plan'] ? __(ucfirst(str_replace('_', ' ', $o['plan']->meal_plan))).' · ' : '' }}{{ ! $o['plan'] || $o['plan']->is_refundable ? __('Free cancellation until :h hours before check-in', ['h' => $o['plan']->free_cancel_hours ?? 24]) : __('Non-refundable') }}</div></div>
                    <div class="text-right"><div class="text-lg font-semibold tabular-nums">{{ \App\Support\Money::format($o['quote']['gross'], $o['quote']['currency']) }}</div><div class="text-sm text-muted">{{ count($o['quote']['nights']) }} {{ __('nights, taxes included') }}</div></div>
                    <x-modal :title="$ty->name.' · '.($o['plan']->name ?? __('Standard rate'))" :button="__('Book')" kind="btn btn-primary">
                        <form method="post" action="{{ route('site.book', [$t->slug, $p->slug]) }}" class="space-y-4" @if (request()->is('widget/*')) target="_blank" @endif>@csrf
                            @foreach (['room_type_id' => $ty->id, 'rate_plan_id' => $o['plan']?->id, 'arrival' => $q['arrival'], 'departure' => $q['departure'], 'adults' => $q['adults'], 'children' => $q['children'], 'currency' => $q['currency'], 'promo' => $q['promo'], 'idempotency_key' => (string) Str::uuid()] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                            <div hidden><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
                            <table class="w-full text-sm">@foreach ($o['quote']['taxes'] as $tx)<tr><td class="py-0.5 text-muted">{{ $tx['name'] }}</td><td class="text-right tabular-nums">{{ \App\Support\Money::format($tx['amount'], $q['currency']) }}</td></tr>@endforeach<tr class="font-semibold"><td class="py-1">{{ __('Total per room') }}</td><td class="text-right tabular-nums">{{ \App\Support\Money::format($o['quote']['gross'], $q['currency']) }}</td></tr></table>
                            <div class="grid grid-cols-2 gap-3"><x-field name="first_name" :label="__('First name')" required /><x-field name="last_name" :label="__('Last name')" required /></div>
                            <x-field name="email" :label="__('Email')" type="email" required /><x-field name="phone" :label="__('Phone, with country code')" type="tel" required />
                            <x-field name="quantity" :label="__('Number of rooms')" :options="array_combine($r = range(1, min(5, $x['free'])), $r)" /><x-field name="special_requests" :label="__('Special requests')" type="textarea" />
                            <label class="flex gap-2.5 text-sm"><input type="checkbox" name="terms" value="1" required class="mt-0.5 size-4 accent-(--brand)"> {{ __('I accept the booking and cancellation terms') }}</label>
                            <label class="flex gap-2.5 text-sm"><input type="checkbox" name="marketing" value="1" class="mt-0.5 size-4 accent-(--brand)"> {{ __('Send me occasional offers') }}</label>
                            <button class="btn btn-primary w-full">{{ __('Confirm booking') }}</button>
                        </form>
                    </x-modal>
                </div>
            @endforeach
        </div>
    </article>
@endforeach
