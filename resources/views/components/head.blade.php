@props(['title', 'brand' => null, 'icon' => null])
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="number-format" content="{{ implode('', \App\Support\Numbers::seps()) }}">
<title>{{ $title }}</title>
<link rel="icon" href="{{ $icon ?? '/icon.svg' }}">
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="{{ $brand ?? '#0f5c4d' }}">
@vite(['resources/css/app.css', 'resources/js/app.js'])
@if ($brand)
    @php
        [$cr, $cg, $cb] = sscanf($brand, '#%02x%02x%02x');
        $lin = fn ($c) => ($c /= 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $lum = 0.2126 * $lin($cr) + 0.7152 * $lin($cg) + 0.0722 * $lin($cb);
    @endphp
    <style>:root{--brand:{{ $brand }};--brand-ink:{{ $lum > 0.36 ? '#14201c' : '#ffffff' }}}</style>
@endif
