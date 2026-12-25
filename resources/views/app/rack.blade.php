@php
    $dates = collect(range(0, $days - 1))->map(fn ($i) => $from->addDays($i));
    $today = $p->today()->toDateString();
    $w = $days > 30 ? 34 : ($days > 14 ? 46 : 72);
    $to = $from->addDays($days)->toDateString();
    $byRoom = $bars->whereNotNull('room_id')->groupBy('room_id');
    $tray = $bars->whereNull('room_id')->where('status', 'booked');
    $colour = ['booked' => 'bg-brand text-brand-ink', 'in_house' => 'bg-info text-surface', 'departed' => 'bg-sunk text-muted'];
    $can = auth()->user()->allowed('reservations.manage');
    $q = fn ($o) => route('app.rack', array_merge(request()->only('room_type_id', 'floor', 'status'), ['from' => $from->toDateString(), 'days' => $days], $o));
@endphp
<x-layouts.app :title="__('Room calendar')">
    <x-page :title="__('Room calendar')">
        <a class="btn" href="{{ $q(['from' => $from->subDays($days)->toDateString()]) }}">Earlier</a><a class="btn" href="{{ $q(['from' => $p->today()->subDay()->toDateString()]) }}">Today</a><a class="btn" href="{{ $q(['from' => $to]) }}">Later</a>
        @can('rooms.manage')<x-modal title="Block a room" button="Block a room"><form method="post" action="{{ route('app.blocks') }}" class="space-y-4">@csrf<x-field name="room_id" label="Room" :options="$rooms->pluck('number', 'id')" /><div class="grid grid-cols-2 gap-3"><x-field name="starts_on" label="First night" type="date" :value="$today" required /><x-field name="ends_on" label="Free again on" type="date" required /></div><x-field name="reason" label="Reason" required /><button class="btn btn-primary w-full">Block</button></form></x-modal>@endcan
    </x-page>
    <form class="mb-3 flex flex-wrap gap-2" onchange="this.submit()"><input type="hidden" name="from" value="{{ $from->toDateString() }}"><select name="days" class="input w-auto" aria-label="Days shown">@foreach ([1, 7, 14, 30, 60, 90] as $d)<option value="{{ $d }}" @selected($d === $days)>{{ $d }} {{ $d === 1 ? 'day' : 'days' }}</option>@endforeach</select>
        <select name="room_type_id" class="input w-auto" aria-label="Room type"><option value="">All room types</option>@foreach ($types as $t)<option value="{{ $t->id }}" @selected(request('room_type_id') == $t->id)>{{ $t->name }}</option>@endforeach</select>
        @if ($floors->isNotEmpty())<select name="floor" class="input w-auto" aria-label="Floor"><option value="">All floors</option>@foreach ($floors as $f)<option @selected(request('floor') == $f)>{{ $f }}</option>@endforeach</select>@endif
        <select name="status" class="input w-auto" aria-label="Room status"><option value="">Any status</option>@foreach (\App\Models\Room::STATUSES as $s)<option @selected(request('status') === $s)>{{ $s }}</option>@endforeach</select></form>
    <div x-data="rack">
        @if ($tray->isNotEmpty())<div class="card mb-3 p-3"><div class="mb-2 text-sm font-medium">Not assigned to a room{{ $can ? ': drag onto a room, or open the booking' : '' }}</div><div class="flex flex-wrap gap-2">@foreach ($tray as $b)<a href="{{ route('app.reservations.show', $b->reservation_id) }}" draggable="{{ $can ? 'true' : 'false' }}" x-on:dragstart="drag = { url: '{{ route('app.lines.move', $b) }}', tray: true, arrival: '{{ $b->arrival->toDateString() }}', offset: 0 }" class="rounded-md bg-warnbg px-2.5 py-1.5 text-xs font-medium text-warn">{{ $b->reservation->guest->name }} · {{ $types->firstWhere('id', $b->room_type_id)?->code }} · {{ $b->arrival->format('d M') }} to {{ $b->departure->format('d M') }}</a>@endforeach</div></div>@endif
        <div class="card overflow-x-auto">
            <div class="min-w-max" style="--w:{{ $w }}px">
                <div class="sticky top-0 z-10 flex border-b border-line bg-surface text-center text-xs"><div class="sticky left-0 z-10 w-36 shrink-0 border-r border-line bg-surface px-3 py-2 text-left font-medium">Room</div>@foreach ($dates as $d)<div @class(['w-(--w) shrink-0 border-r border-line py-1.5', 'bg-sunk' => $d->isWeekend(), 'font-bold text-brand dark:text-ok' => $d->toDateString() === $today])><div class="text-muted">{{ $d->isoFormat($days > 30 ? 'dd' : 'ddd') }}</div>{{ $d->format('j') }}@if ($loop->first || $d->day === 1)<div class="text-[10px]">{{ $d->format('M') }}</div>@endif</div>@endforeach</div>
                @forelse ($rooms as $r)
                    <div class="relative flex h-11 border-b border-line last:border-0">
                        <div class="sticky left-0 z-[5] flex w-36 shrink-0 items-center gap-2 border-r border-line bg-surface px-3 text-sm"><span class="font-semibold">{{ $r->number }}</span><span class="truncate text-xs text-muted">{{ $r->status === 'ready' ? $r->roomType->code : $r->status }}</span></div>
                        @foreach ($dates as $d)<div @class(['w-(--w) shrink-0 border-r border-line', 'bg-sunk/60' => $d->isWeekend()]) @if ($can) x-on:dragover.prevent="over = '{{ $r->id }}-{{ $d->toDateString() }}'" x-on:drop.prevent="drop({{ $r->id }}, '{{ $d->toDateString() }}')" :class="over === '{{ $r->id }}-{{ $d->toDateString() }}' && 'bg-okbg!'" x-on:dblclick="location = '{{ route('app.reservations.create', ['room_type_id' => $r->room_type_id, 'room_id' => $r->id, 'arrival' => $d->toDateString()]) }}'" @endif></div>@endforeach
                        @foreach ($byRoom[$r->id] ?? [] as $b)
                            @php $s = max(0, (int) $from->diffInDays($b->arrival, false)); $e = min($days, (int) $from->diffInDays($b->departure, false)); $cut = $b->arrival < $from; @endphp
                            @if ($e > $s)<a href="{{ route('app.reservations.show', $b->reservation_id) }}" draggable="{{ $can && $b->status !== 'departed' ? 'true' : 'false' }}" x-on:dragstart="drag = { url: '{{ route('app.lines.move', $b) }}', house: {{ $b->status === 'in_house' ? 'true' : 'false' }}, offset: Math.floor(($event.offsetX) / {{ $w }}) + {{ $cut ? (int) $b->arrival->diffInDays($from) : 0 }}, arrival: '{{ $b->arrival->toDateString() }}' }" title="{{ $b->reservation->guest->name }}, {{ $b->reservation->reference }}, {{ $b->arrival->format('d M') }} to {{ $b->departure->format('d M') }}, {{ $b->reservation->status }}" class="absolute top-1.5 z-[4] flex h-8 items-center overflow-hidden rounded-md px-2 text-xs font-medium {{ in_array($b->reservation->status, ['hold', 'tentative']) ? 'bg-warnbg text-warn' : $colour[$b->status] }}" style="left:calc(9rem + {{ $s }} * var(--w) + 3px);width:calc({{ $e - $s }} * var(--w) - 6px)"><span class="truncate">{{ $b->reservation->guest->name }}</span></a>@endif
                        @endforeach
                        @foreach ($blocks->where('room_id', $r->id) as $b)
                            @php $s = max(0, (int) $from->diffInDays($b->starts_on, false)); $e = min($days, (int) $from->diffInDays($b->ends_on, false)); @endphp
                            @if ($e > $s)<div class="absolute top-1.5 z-[4] flex h-8 items-center gap-1 overflow-hidden rounded-md bg-badbg px-2 text-xs font-medium text-bad" title="{{ $b->reason }}" style="left:calc(9rem + {{ $s }} * var(--w) + 3px);width:calc({{ $e - $s }} * var(--w) - 6px)"><span class="truncate">{{ $b->reason }}</span>@if (! $b->maintenance_request_id && auth()->user()->allowed('rooms.manage'))<form method="post" action="{{ route('app.blocks.release', $b) }}">@csrf @method('delete')<button aria-label="Remove block" class="px-1">×</button></form>@endif</div>@endif
                        @endforeach
                    </div>
                @empty<x-empty>No rooms match. <a class="link" href="{{ route('app.resource.create', 'rooms') }}">Add a room</a></x-empty>@endforelse
            </div>
        </div>
        @if ($can)<p class="mt-2 text-[13px] text-muted">Drag a booking to move it. Double-click a free night to book it.</p>@endif
    </div>
</x-layouts.app>
