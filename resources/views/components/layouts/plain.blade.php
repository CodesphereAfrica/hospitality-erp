@props(['title', 'wide' => false, 'org' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head><x-head :title="$title.' · '.config('app.name')" :brand="$org?->brand_color" /></head>
<body>
<main class="mx-auto grid min-h-dvh {{ $wide ? 'max-w-3xl' : 'max-w-md' }} content-center px-4 py-10">
    <a href="{{ route('home') }}" class="mb-6 flex items-center gap-3 font-semibold">@if ($org?->logo_path)<img src="{{ route('site.logo', $org->slug) }}?v={{ substr(md5($org->logo_path), 0, 8) }}" alt="" class="h-11 max-w-40 object-contain">@else<img src="/icon.svg" alt="" class="size-9">@endif{{ $org->display_name ?? config('app.name') }}</a>
    <div class="card p-6 sm:p-7"><h1 class="mb-5">{{ $title }}</h1><x-flash :list="false" />{{ $slot }}</div>
</main>
</body>
</html>
