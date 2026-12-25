<x-layouts.site :title="$p->name" :t="$t" :p="$p" :description="$p->description">
    <x-slot:head><link rel="canonical" href="{{ route('site.property', [$t->slug, $p->slug]) }}"><meta property="og:title" content="{{ $p->name }}"><script type="application/ld+json">{!! json_encode(array_filter(['@context' => 'https://schema.org', '@type' => 'LodgingBusiness', 'name' => $p->name, 'description' => $p->description, 'telephone' => $p->phone, 'email' => $p->email, 'address' => ['@type' => 'PostalAddress', 'streetAddress' => $p->address, 'addressLocality' => $p->city, 'addressCountry' => $p->country], 'checkinTime' => substr($p->check_in_time, 0, 5), 'checkoutTime' => substr($p->check_out_time, 0, 5)]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script></x-slot:head>
    <h1 class="text-3xl!">{{ $p->name }}</h1>
    <p class="mt-1 text-muted">{{ collect([$p->address, $p->city])->filter()->implode(', ') }}@if ($reviews->n) · {{ number_format($reviews->a, 1) }}/5 ({{ $reviews->n }})@endif</p>
    @if ($p->description)<p class="mt-4 max-w-prose whitespace-pre-line">{{ $p->description }}</p>@endif
    <div class="mt-6">@include('site._search')</div>
    @if ($results !== null)@include('site._results')
    @else<h2 class="mt-9 text-xl!">{{ __('Rooms') }}</h2><div class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">@foreach ($types as $ty)<div class="card overflow-hidden">@if ($ty->photo_path)<img src="{{ route('site.photo', [$t->slug, $ty->id]) }}" alt="{{ $ty->name }}" class="h-44 w-full object-cover" loading="lazy">@endif<div class="p-4"><h3 class="font-semibold">{{ $ty->name }}</h3><p class="mt-1 text-sm text-muted">{{ __('Sleeps') }} {{ $ty->max_occupancy }}@if ($ty->amenities) · {{ $ty->amenities }}@endif</p></div></div>@endforeach</div>@endif
    @if ($p->policies)<h2 class="mt-9 text-xl!">{{ __('Good to know') }}</h2><p class="mt-2 max-w-prose whitespace-pre-line text-sm">{{ $p->policies }}</p>@endif
</x-layouts.site>
