@props(['props', 'chosen' => null, 'k' => 'new'])
{{-- Which guest houses a person may work in. --}}
<fieldset x-data="{ a: '{{ $chosen ? 'some' : ($props->count() > 1 && $k === 'new' ? '' : 'all') }}' }">
    <legend class="label">Which properties can this person use?<x-req /></legend>
    <div class="space-y-2">
        <label class="flex min-h-10 cursor-pointer items-center gap-2.5 rounded-lg border border-line px-3 text-sm" :class="a === 'all' && 'border-brand! bg-sunk'"><input type="radio" name="access" value="all" x-model="a" required class="size-4 accent-(--brand)">All properties, including ones added later</label>
        <label class="flex min-h-10 cursor-pointer items-center gap-2.5 rounded-lg border border-line px-3 text-sm" :class="a === 'some' && 'border-brand! bg-sunk'"><input type="radio" name="access" value="some" x-model="a" class="size-4 accent-(--brand)">Only the ones I choose</label>
        <div x-cloak x-show="a === 'some'" class="space-y-1 pl-3">
            @foreach ($props as $p)<label class="flex min-h-10 cursor-pointer items-center gap-2.5 text-sm"><input type="checkbox" name="property_ids[]" value="{{ $p->id }}" :disabled="a !== 'some'" class="size-4 accent-(--brand)" @checked(in_array($p->id, $chosen ?? []))><span><b class="font-medium">{{ $p->name }}</b><span class="block text-[13px] text-muted">{{ collect([$p->address, $p->city])->filter()->implode(', ') ?: 'No address recorded' }}</span></span></label>@endforeach
        </div>
    </div>
</fieldset>
