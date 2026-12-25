@props(['list' => true])
<div x-data="{ items: [] }" x-on:toast.window="const t = { id: uid(), ...$event.detail }; items.push(t); setTimeout(() => items = items.filter(i => i.id !== t.id), t.bad ? 9000 : 5000)" class="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex flex-col items-center gap-2 px-4" role="status" aria-live="polite">
    <template x-for="i in items" :key="i.id"><div class="pointer-events-auto max-w-lg rounded-lg px-4 py-3 text-sm font-medium shadow-lg" :class="i.bad ? 'bg-badbg text-bad' : 'bg-ink text-page'" x-text="i.message"></div></template>
</div>
@if (session('ok') || session('error') || ($list && $errors->any()))
    <div class="noprint mb-4 space-y-2">
        @if (session('ok'))<div role="status" class="rounded-lg bg-okbg px-4 py-3 text-sm font-medium text-ok">{{ session('ok') }}</div>@endif
        @if (session('error'))<div role="alert" class="rounded-lg bg-badbg px-4 py-3 text-sm font-medium text-bad">{{ session('error') }}</div>@endif
        @if ($list && $errors->any())<div role="alert" class="rounded-lg bg-badbg px-4 py-3 text-sm font-medium text-bad">@foreach (array_unique($errors->all()) as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    </div>
@endif
@if (session('link'))
    <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg bg-infobg px-4 py-3 text-sm text-info" x-data><input readonly class="input flex-1" aria-label="Link to share" value="{{ session('link') }}" x-ref="l" x-on:focus="$el.select()"><button type="button" class="btn btn-sm" x-on:click="navigator.clipboard?.writeText($refs.l.value); toast('Copied')">Copy link</button></div>
@endif
