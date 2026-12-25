@props(['title', 'button', 'kind' => 'btn', 'icon' => null, 'open' => false])
<div x-data @if ($open) x-init="$refs.d.showModal()" @endif class="inline-block">
    <button type="button" class="{{ $kind }}" x-on:click="$refs.d.showModal()">@if ($icon)<i data-lucide="{{ $icon }}" class="size-4"></i>@endif{{ $button }}</button>
    <dialog x-ref="d" class="m-auto w-[min(34rem,calc(100vw-2rem))] rounded-xl border border-line bg-surface p-0 text-left text-ink backdrop:bg-black/50" x-on:click="$event.target === $el && $el.close()">
        <div class="flex items-center justify-between border-b border-line px-5 py-3.5"><h2>{{ $title }}</h2><button type="button" class="btn btn-sm" aria-label="Close" x-on:click="$refs.d.close()"><i data-lucide="x" class="size-4"></i></button></div>
        <div class="space-y-4 whitespace-normal p-5">{{ $slot }}</div>
    </dialog>
</div>
