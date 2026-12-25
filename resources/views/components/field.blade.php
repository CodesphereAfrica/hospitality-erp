@props(['name', 'label', 'type' => 'text', 'value' => null, 'options' => null, 'blank' => null, 'help' => null, 'star' => null, 'empty' => null, 'above' => false, 'minus' => false])
@php
    $key = str_replace(['[', ']'], ['.', ''], $name);
    $id = 'f_'.preg_replace('/\W+/', '_', $name).'_'.substr(md5($name.$label.($attributes->get('form') ?? '').$attributes->get('data-k')), 0, 5);
    $v = old($key, $value);
    $err = $errors->first($key);
    // A choice list with no empty option always has an answer, so it counts as required too.
    $must = $star ?? ($attributes->has('required') ? (bool) $attributes->get('required') : ($options !== null && $blank === null));
    $ph = $attributes->get('placeholder') ?? \App\Support\Placeholders::for($name, $type);
    // An empty number box fills itself in: with "empty" when given, else the lowest allowed number, else 0 when an answer is needed.
    $num = $type === 'number' || $type === 'money';
    $fill = ! $num || $empty === false ? null : ($empty ?? ($attributes->has('min') ? max(0, (float) $attributes->get('min')) : ($must ? 0 : null)));
    if ($num && ($v === null || $v === '') && $fill !== null) $v = $fill;
    if ($type === 'money') $v = \App\Support\Numbers::show($v);
    if ($num && ! $attributes->get('placeholder')) $ph = $fill === null ? ($must ? '' : 'Optional') : (string) $fill;
    $rest = $attributes->except(['class', 'placeholder', 'required']);
@endphp
<div {{ $attributes->only('class') }}>
    @if ($type === 'bool')
        <label class="flex min-h-10 items-center gap-2.5 text-sm font-medium"><input type="hidden" name="{{ $name }}" value="0"><input type="checkbox" name="{{ $name }}" value="1" class="size-4 accent-(--brand)" @checked($v) {{ $rest }}> {{ $label }}</label>
    @else
        <label class="label" for="{{ $id }}">{{ $label }}@if ($must)<x-req />@endif</label>
        @if ($options !== null)
            <select id="{{ $id }}" name="{{ $name }}" @class(['input', 'border-bad!' => $err]) @required($must) @if ($err) aria-invalid="true" @endif {{ $rest }}>
                @if ($blank !== null)<option value="">{{ $blank }}</option>@endif
                @foreach ($options as $k => $o)<option value="{{ $k }}" @selected((string) $v === (string) $k)>{{ $o }}</option>@endforeach
            </select>
        @elseif ($type === 'textarea')
            <textarea id="{{ $id }}" name="{{ $name }}" rows="3" @class(['input', 'border-bad!' => $err]) placeholder="{{ $ph }}" @required($must) @if ($err) aria-invalid="true" @endif {{ $rest }}>{{ $v }}</textarea>
        @elseif ($type === 'password')
            <div class="relative" x-data="{ show: false }">
                <input id="{{ $id }}" name="{{ $name }}" type="password" :type="show ? 'text' : 'password'" @class(['input pr-16!', 'border-bad!' => $err]) placeholder="{{ $ph }}" @required($must) @if ($err) aria-invalid="true" @endif {{ $rest }}>
                <button type="button" class="absolute inset-y-0 right-0 rounded-r-lg px-3 text-[13px] font-medium text-muted hover:text-ink" x-on:click="show = !show" :aria-pressed="show" x-text="show ? 'Hide' : 'Show'" aria-label="Show or hide {{ strtolower($label) }}">Show</button>
            </div>
        @else
            <input id="{{ $id }}" name="{{ $name }}" type="{{ $type === 'money' ? 'text' : $type }}" @class(['input', 'border-bad!' => $err]) value="{{ $type === 'file' ? '' : $v }}" placeholder="{{ $ph }}" @if ($type === 'number') step="any" inputmode="decimal" @elseif ($type === 'money') inputmode="decimal" autocomplete="off" maxlength="22" data-money @if ($above) data-above @endif @if ($minus) data-minus @endif @endif @if ($fill !== null) data-empty="{{ $fill }}" @endif @required($must) @if ($err) aria-invalid="true" @endif {{ $rest }}>
        @endif
    @endif
    @if ($err)<p class="mt-1 text-sm text-bad">{{ $err }}</p>@elseif ($help)<p class="mt-1 text-[13px] text-muted">{{ $help }}</p>@endif
</div>
