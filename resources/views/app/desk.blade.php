@php $M = \App\Support\Money::class; @endphp
<x-layouts.app :title="__('Front desk')">
    <x-page :title="__('Front desk')" :sub="\Carbon\Carbon::parse($today)->translatedFormat('l j F')"><a class="btn" href="{{ route('app.reservations.create') }}">Walk-in</a></x-page>
    <div class="grid gap-4 xl:grid-cols-[1fr_22rem]">
        <div class="space-y-4">
            <x-card title="Arrivals ({{ $arrivals->count() }})" :pad="false">
                @if ($arrivals->isEmpty())<x-empty>Everyone due today has arrived.</x-empty>@else
                <table class="table"><thead><tr><th>Guest</th><th>Room</th><th>Until</th><th></th></tr></thead><tbody>@foreach ($arrivals as $a)
                    <tr><td><a class="link" href="{{ route('app.reservations.show', $a->reservation) }}">{{ $a->reservation->guest->name }}</a><div class="text-muted">{{ $a->reservation->reference }}@if ($a->arrival->toDateString() < $today) · <span class="text-bad">due {{ $a->arrival->format('d M') }}</span>@endif</div></td><td>{{ $a->room?->number ?? 'Not assigned' }}<div class="text-muted">{{ $a->roomType->name }}</div></td><td>{{ $a->departure->format('d M') }}</td>
                    <td class="n">@can('frontdesk.manage')<x-modal :title="'Check in '.$a->reservation->guest->name" button="Check in" kind="btn btn-primary btn-sm"><form method="post" action="{{ route('app.checkin', $a) }}" class="space-y-4">@csrf
                        <x-field name="room_id" label="Room" :options="$rooms->filter(fn ($r) => $r->status === 'ready' && ($r->id === $a->room_id || (! $a->room_id && $r->room_type_id === $a->room_type_id)))->mapWithKeys(fn ($r) => [$r->id => $r->number.' · '.$r->roomType->name])" :value="$a->room_id" :blank="$a->room_id && $a->room->status !== 'ready' ? 'Room '.$a->room->number.' is '.$a->room->status : ($a->room_id ? null : 'Choose a room')" />
                        <div class="grid grid-cols-2 gap-3"><x-field name="id_type" :star="(bool) $tenant->setting('require_id')" label="Identity document" :options="['passport' => 'Passport', 'national_id' => 'National ID', 'driving_licence' => 'Driving licence', 'residence_permit' => 'Residence permit']" :value="$a->reservation->guest->id_type" /><x-field name="id_number" label="Number" :help="$a->reservation->guest->id_number ? 'Already recorded' : null" /></div>
                        <button class="btn btn-primary w-full">Check in</button></form></x-modal>@endcan</td></tr>@endforeach</tbody></table>@endif
            </x-card>
            <x-card title="In house ({{ $inhouse->count() }})" :pad="false">
                @if ($inhouse->isEmpty())<x-empty>No guests in house.</x-empty>@else
                <table class="table"><thead><tr><th>Room</th><th>Guest</th><th>Leaves</th><th class="n">Balance now</th><th></th></tr></thead><tbody>@foreach ($inhouse as $s)
                    @php $bal = $s->folio->balance(); $d = $s->reservationRoom->departure->toDateString(); @endphp
                    <tr><td class="font-semibold">{{ $s->room->number }}</td><td><a class="link" href="{{ route('app.reservations.show', $s->reservation) }}">{{ $s->guest->name }}</a>@if ($s->guest->classification === 'vip') <x-badge s="vip" />@endif</td><td>@if ($d <= $today)<span class="font-medium {{ $d < $today ? 'text-bad' : 'text-warn' }}">{{ $d < $today ? 'Overdue' : 'Today' }}</span>@else{{ $s->reservationRoom->departure->format('d M') }}@endif</td><td class="n">{{ $M::format($bal, $s->folio->currency) }}</td>
                    <td class="n"><a class="btn btn-sm" href="{{ route('app.reservations.show', $s->reservation) }}">Open</a></td></tr>@endforeach</tbody></table>@endif
            </x-card>
        </div>
        <div class="space-y-4">
            <x-card title="Rooms"><div class="grid grid-cols-4 gap-2">@foreach ($rooms as $r)
                @php $c = ['ready' => 'bg-okbg text-ok', 'occupied' => 'bg-infobg text-info', 'maintenance' => 'bg-badbg text-bad'][$r->status] ?? 'bg-warnbg text-warn'; @endphp
                <div class="rounded-lg px-2 py-2 text-center {{ $c }}" title="{{ $r->roomType->name }}"><div class="font-semibold">{{ $r->number }}</div><div class="truncate text-xs">{{ ucfirst($r->status) }}</div></div>@endforeach</div></x-card>
            <x-card title="Guest requests" :pad="false">@forelse ($requests as $q)<a href="{{ route('app.requests') }}" class="flex justify-between gap-3 border-b border-line px-5 py-3 text-sm last:border-0"><span><b>{{ $q->room->number }}</b> {{ \App\Http\Controllers\PortalController::SERVICES[$q->category][0] ?? $q->category }}</span><x-badge :s="$q->status" /></a>@empty<x-empty>Nothing waiting.</x-empty>@endforelse</x-card>
        </div>
    </div>
</x-layouts.app>
