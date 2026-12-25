@props(['name' => 'logo', 'label' => 'Logo', 'current' => null, 'help' => null])
<div {{ $attributes }} x-data="{ url: @js($current), gone: false, pick(e) { const f = e.target.files[0]; if (!f) return; if (f.size > 2097152) { toast('Choose a picture under 2 MB.', true); e.target.value = ''; return; } this.url = URL.createObjectURL(f); this.gone = false } }">
    <span class="label">{{ $label }}</span>
    <div class="flex flex-wrap items-center gap-4">
        <div class="grid h-20 w-36 place-items-center overflow-hidden rounded-lg border border-dashed border-line bg-sunk p-2">
            <img x-cloak x-show="url" :src="url || ''" alt="Logo preview" class="max-h-full max-w-full object-contain"><span x-show="!url" class="text-[13px] text-muted">No logo yet</span>
        </div>
        <div class="space-y-2">
            <label class="btn cursor-pointer"><span x-text="url ? 'Change logo' : 'Upload logo'">Upload logo</span><input type="file" name="{{ $name }}" x-ref="f" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="pick($event)"></label>
            <button type="button" x-cloak x-show="url" class="btn btn-sm" x-on:click="url = null; gone = true; $refs.f.value = ''">Remove</button>
            <input type="hidden" name="remove_{{ $name }}" :value="gone ? 1 : 0">
            <p class="text-[13px] text-muted">PNG, JPG or WebP, up to 2 MB.</p>
        </div>
    </div>
    @error($name)<p class="mt-1 text-sm text-bad">{{ $message }}</p>@enderror
    @if ($help)<p class="mt-2 text-[13px] text-muted">{{ $help }}</p>@endif
</div>
