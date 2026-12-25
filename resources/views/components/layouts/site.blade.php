@props(['title', 't', 'description' => null, 'p' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head><x-head :title="$title" :brand="$t->brand_color" />@if ($description)<meta name="description" content="{{ Str::limit(strip_tags($description), 155) }}">@endif{{ $head ?? '' }}</head>
<body>
<header class="border-b border-line bg-surface"><div class="mx-auto flex max-w-6xl items-center gap-3 px-4 py-3">
    @if ($p?->logo_path || $t->logo_path)<img src="{{ route('site.logo', array_filter(['tenant' => $t->slug, 'property' => $p?->logo_path ? $p->id : null, 'v' => substr(md5($p?->logo_path ?? $t->logo_path), 0, 8)])) }}" alt="" class="h-11 max-w-36 object-contain">@endif<span class="font-semibold">{{ $p?->logo_path ? $p->name : $t->display_name }}</span>
    <nav class="ml-auto flex gap-1 text-sm" aria-label="Language">@foreach (config('erp.locales') as $k => $l)<a href="{{ route('site.locale', $k) }}" @class(['rounded-md px-2 py-1', 'bg-sunk font-medium' => app()->getLocale() === $k, 'text-muted' => app()->getLocale() !== $k]) lang="{{ $k }}" title="{{ $l }}">{{ strtoupper($k) }}</a>@endforeach</nav>
</div></header>
<main class="mx-auto max-w-6xl px-4 py-8"><x-flash />{{ $slot }}</main>
<footer class="mx-auto max-w-6xl px-4 py-8 text-sm text-muted">{{ collect([$t->display_name, $t->address, $t->city, $t->phone, $t->email])->filter()->implode(' · ') }}</footer>
</body>
</html>
