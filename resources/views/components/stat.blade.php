@props(['label', 'value', 'note' => null])
<div class="card px-4 py-3.5"><div class="text-sm text-muted">{{ $label }}</div><div class="mt-1 text-xl font-semibold tabular-nums">{{ $value }}</div>@if ($note)<div class="mt-0.5 text-[13px] text-muted">{{ $note }}</div>@endif</div>
