@props(['title', 'sub' => null])
<div class="mb-5 flex flex-wrap items-end justify-between gap-3"><div><h1>{{ $title }}</h1>@if ($sub)<p class="mt-1 max-w-2xl text-sm text-muted">{{ $sub }}</p>@endif</div><div class="noprint flex flex-wrap gap-2">{{ $slot }}</div></div>
