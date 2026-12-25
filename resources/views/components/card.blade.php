@props(['title' => null, 'pad' => true])
<section {{ $attributes->class('card') }}>
    @if ($title || isset($actions))<div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3"><h2>{{ $title }}</h2>{{ $actions ?? '' }}</div>@endif
    <div @class(['p-5' => $pad, 'overflow-x-auto' => ! $pad])>{{ $slot }}</div>
</section>
