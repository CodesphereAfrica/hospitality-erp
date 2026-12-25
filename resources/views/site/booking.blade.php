@php $t = \App\Support\Tenancy::current()->tenant(); $M = \App\Support\Money::class; @endphp
<x-layouts.site :title="__('Booking').' '.$r->reference" :t="$t" :p="$r->property">
    <x-slot:head><meta name="robots" content="noindex"></x-slot:head>
    <div class="mx-auto max-w-2xl">
        <div class="flex flex-wrap items-center gap-3"><h1>{{ __('Booking') }} {{ $r->reference }}</h1><x-badge :s="$r->status" /></div>
        <p class="mt-1 text-muted">{{ $r->property->name }}</p>
        @if ($r->status === 'hold')<p class="mt-4 rounded-lg bg-warnbg px-4 py-3 text-sm text-warn">{{ __('Pay before :t to keep this room.', ['t' => $r->hold_expires_at->setTimezone($r->property->timezone)->format('H:i')]) }}</p>@endif
        <dl class="card mt-5 divide-y divide-line px-5 text-sm">
            @foreach ([__('Guest') => $r->guest->name, __('Arrival') => $r->arrival->format('d M Y').', '.substr($r->property->check_in_time, 0, 5), __('Departure') => $r->departure->format('d M Y').', '.substr($r->property->check_out_time, 0, 5), __('Rooms') => $r->rooms->countBy('roomType.name')->map(fn ($n, $k) => "$n × $k")->implode(', '), __('Total') => $M::format($r->total, $r->currency), __('Paid') => $M::format($r->folio->paid(), $r->currency)] as $k => $v)<div class="flex justify-between gap-4 py-3"><dt class="text-muted">{{ $k }}</dt><dd class="text-right font-medium">{{ $v }}</dd></div>@endforeach
        </dl>
        @if (in_array($r->status, ['hold', 'confirmed', 'checked_in']) && $M::cmp($due, 0) > 0 && $providers)
            <form method="post" action="{{ route('site.pay', $r->public_token) }}" class="card mt-4 space-y-4 p-5">@csrf<h2>{{ __('Pay online') }}: {{ $M::format($due, $r->currency) }}</h2><x-field name="provider" :label="__('Payment method')" :options="$providers" /><x-field name="payer" :label="__('Phone number, for mobile money')" type="tel" :value="$r->guest->phone" /><button class="btn btn-primary w-full">{{ __('Pay now') }}</button></form>
        @endif
        @if (in_array($r->status, ['confirmed', 'hold']))
            <div class="mt-4"><x-modal :title="__('Cancel this booking?')" :button="__('Cancel booking')" kind="btn btn-danger"><p class="text-sm">{{ $M::cmp($fee, 0) > 0 ? __('Cancelling now costs :a.', ['a' => $M::format($fee, $r->currency)]) : __('You can cancel free of charge.') }}</p><form method="post" action="{{ route('site.cancel', $r->public_token) }}">@csrf<button class="btn btn-danger w-full">{{ __('Yes, cancel it') }}</button></form></x-modal></div>
        @endif
        @if ($r->status === 'checked_out' && ! $given)<form method="post" action="{{ route('site.review', $r->public_token) }}" class="card mt-4 space-y-4 p-5">@csrf<h2>{{ __('How was your stay?') }}</h2><x-field name="rating" :label="__('Rating')" :options="[5 => '5', 4 => '4', 3 => '3', 2 => '2', 1 => '1']" /><x-field name="comments" :label="__('Comments')" type="textarea" /><button class="btn btn-primary">{{ __('Send') }}</button></form>@endif
    </div>
</x-layouts.site>
