@php
    use App\Services\DashboardService as D;
    $M = \App\Support\Money::class; $cur = $tenant->currency; $f = fn ($v) => $M::format($v, $cur);
    $lab = fn ($rows) => array_map(fn ($d) => date('j M', strtotime($d['date'])), $rows);
    $on = fn ($k) => ! in_array($k, $s['hidden'], true) && (! D::BOXES[$k][1] || $money);
    $many = $s['all']->count() > 1; $n = $s['days']; $names = $s['all']->whereIn('id', $s['ids'])->pluck('name');
    $stats = collect(['occupancy', 'arrivals', 'ready', 'owed', 'revenue', 'adr', 'revpar', 'cancelled'])->filter($on);
    $boxes = array_filter(D::BOXES, fn ($b, $k) => (! $b[1] || $money) && ($k !== 'compare' || $many), ARRAY_FILTER_USE_BOTH);
@endphp
<x-layouts.app :title="__('Dashboard')">
    <x-page :title="count($s['ids']) === 1 ? $names->first() : (count($s['ids']) === $s['all']->count() ? __('All properties') : __('My selected properties'))" :sub="\Carbon\Carbon::parse($m['today'])->translatedFormat('l j F Y').(count($s['ids']) > 1 ? ' · '.($names->count() <= 3 ? $names->implode(', ') : $names->count().' properties') : '')">
        <form class="flex flex-wrap gap-2" onchange="this.submit()">
            @if ($many)<select name="view" class="input w-auto max-w-60" aria-label="Which properties to show">@if ($s['saved'] && count($s['saved']) < $s['all']->count())<option value="mine" @selected($s['view'] === 'mine')>My selection ({{ count($s['saved']) }})</option>@endif<option value="all" @selected($s['view'] === 'all' || (! $s['saved'] && $s['view'] === 'mine'))>All properties</option>@foreach ($s['all'] as $p)<option value="{{ $p->id }}" @selected($s['view'] === (string) $p->id)>{{ $p->name }}{{ $p->city ? ', '.$p->city : '' }}</option>@endforeach</select>@endif
            <select name="days" class="input w-auto" aria-label="Period">@foreach (D::PERIODS as $d => $l)<option value="{{ $d }}" @selected($d === $n)>{{ $l }}</option>@endforeach</select>
        </form>
        <x-modal title="Choose what your dashboard shows" button="Customize" icon="settings"><form method="post" action="{{ route('app.dashboard.save') }}" class="space-y-5" x-data>@csrf
            @if ($many)<fieldset><legend class="label">Properties</legend>@foreach ($s['all'] as $p)<label class="flex min-h-10 cursor-pointer items-center gap-2.5 text-sm"><input type="checkbox" name="properties[]" value="{{ $p->id }}" class="size-4 accent-(--brand)" @checked(! $s['saved'] || in_array($p->id, $s['saved']))><span>{{ $p->name }} <span class="text-muted">{{ $p->city }}</span></span></label>@endforeach</fieldset>@endif
            <x-field name="days" label="Period" :options="D::PERIODS" :value="$s['default_days']" :star="false" />
            <fieldset><legend class="label">Boxes to show</legend><div class="mb-1 flex gap-4 text-sm"><button type="button" class="link" x-on:click="$root.querySelectorAll('[name=\'boxes[]\']').forEach(b => b.checked = true)">Show all</button><button type="button" class="link" x-on:click="$root.querySelectorAll('[name=\'boxes[]\']').forEach(b => b.checked = false)">Hide all</button></div><div class="grid gap-x-4 sm:grid-cols-2">@foreach ($boxes as $k => [$l])<label class="flex min-h-10 cursor-pointer items-center gap-2.5 text-sm"><input type="checkbox" name="boxes[]" value="{{ $k }}" class="size-4 accent-(--brand)" @checked(! in_array($k, $s['hidden']))>{{ $l }}</label>@endforeach</div></fieldset>
            <p class="text-[13px] text-muted">Only you see these choices. They are kept for the next time you sign in.</p>
            <div class="flex gap-2"><button class="btn btn-primary flex-1">Save</button><button class="btn" name="reset" value="1">Reset</button></div></form></x-modal>
        @can('settings.manage')<a class="btn" href="{{ route('app.resource.create', 'properties') }}"><i data-lucide="plus" class="size-4"></i>Add property</a>@endcan
    </x-page>
    @if ($setup)<x-card title="Finish setting up" class="mb-5"><ol class="list-decimal space-y-1.5 pl-5 text-sm"><li><a class="link" href="{{ route('app.resource.create', 'room-types') }}">Add your room types</a> with their nightly rates.</li><li><a class="link" href="{{ route('app.resource.create', 'rooms') }}">Add rooms</a>.</li><li><a class="link" href="{{ route('app.settings') }}">Add your logo and company details</a>.</li><li><a class="link" href="{{ route('app.resource', 'taxes') }}">Check your taxes</a>.</li><li><a class="link" href="{{ route('app.users') }}">Add your team</a>.</li></ol></x-card>@endif
    @if ($stats->isNotEmpty())<div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($stats as $k) @switch($k)
            @case('occupancy')<x-stat label="Occupancy now" :value="$m['occupancy'].'%'" :note="$m['occupied'].' of '.$m['rooms'].' rooms'" />@break
            @case('arrivals')<x-stat label="Arrivals today" :value="$m['arrivals']" :note="$m['departures'].' due to leave'" />@break
            @case('ready')<x-stat label="Rooms ready" :value="$m['ready']" :note="$m['turning'].' being cleaned, '.$m['out'].' out of service'" />@break
            @case('owed')<x-stat label="Guests and companies owe" :value="$f($m['outstanding'])" />@break
            @case('revenue')<x-stat label="Room revenue, {{ $n }} days" :value="$f($m['room_revenue'])" />@break
            @case('adr')<x-stat label="Average daily rate" :value="$f($m['adr'])" note="Per room sold, before tax" />@break
            @case('revpar')<x-stat label="Revenue per available room" :value="$f($m['revpar'])" :note="$m['occ30'].'% occupied over '.$n.' days'" />@break
            @case('cancelled')<x-stat label="Cancelled, {{ $n }} days" :value="$m['cancel_rate'].'%'" :note="$m['returning'].'% of guests came back'" />@break
        @endswitch @endforeach
    </div>@endif
    @if ($m['compare'] && $on('compare'))<x-card title="My properties, {{ $n }} days" :pad="false" class="mt-4"><table class="table"><thead><tr><th>Property</th><th class="n">Rooms</th><th class="n">Arriving today</th><th class="n">In house</th><th class="n">Occupancy</th>@if ($money)<th class="n">Room revenue</th><th class="n">Average rate</th>@endif</tr></thead><tbody>@foreach ($m['compare'] as $r)<tr><td><a class="link" href="{{ route('app.home', ['view' => $r['id'], 'days' => $n]) }}">{{ $r['name'] }}</a> <span class="text-muted">{{ $r['city'] }}</span></td><td class="n">{{ $r['rooms'] }}</td><td class="n">{{ $r['arrivals'] }}</td><td class="n">{{ $r['in_house'] }}</td><td class="n">{{ $r['occupancy'] }}%</td>@if ($money)<td class="n">{{ $f($r['revenue']) }}</td><td class="n">{{ $f($r['adr']) }}</td>@endif</tr>@endforeach</tbody></table></x-card>@endif
    <div class="mt-4 grid gap-4 xl:grid-cols-2">
        @if ($on('chart_revenue'))<x-card title="Room revenue, last {{ $n }} days"><div class="h-56"><canvas role="img" aria-label="Room revenue by day" data-chart="{{ json_encode(['type' => 'bar', 'labels' => $lab($m['daily']), 'series' => [['name' => $cur, 'data' => array_map(fn ($d) => (float) $d['revenue'], $m['daily'])]]]) }}"></canvas></div></x-card>@endif
        @if ($on('chart_occupancy'))<x-card title="Occupancy, last {{ $n }} days"><div class="h-56"><canvas role="img" aria-label="Occupancy by day" data-chart="{{ json_encode(['type' => 'line', 'unit' => '%', 'max' => 100, 'labels' => $lab($m['daily']), 'series' => [['name' => 'Occupancy', 'data' => array_column($m['daily'], 'occupancy')]]]) }}"></canvas></div></x-card>@endif
        @if ($on('chart_forecast'))<x-card title="Booked for the next 14 days"><div class="h-56"><canvas role="img" aria-label="Occupancy already booked" data-chart="{{ json_encode(['type' => 'bar', 'unit' => '%', 'max' => 100, 'labels' => $lab($m['forecast']), 'series' => [['name' => 'Booked', 'data' => array_column($m['forecast'], 'occupancy')]]]) }}"></canvas></div></x-card>@endif
        @if ($on('chart_sources') && count($m['sources']))<x-card title="Where bookings came from, {{ $n }} days"><div class="h-56"><canvas role="img" aria-label="Bookings by channel" data-chart="{{ json_encode(['type' => 'doughnut', 'labels' => $m['sources']->keys()->map(fn ($x) => ucfirst(str_replace('_', ' ', $x))), 'series' => [['name' => 'Bookings', 'data' => $m['sources']->values()]]]) }}"></canvas></div></x-card>@endif
        @if ($on('departments') && $m['departments'])<x-card title="Revenue by department, {{ $n }} days" :pad="false"><table class="table">@foreach ($m['departments'] as $d)<tr><td>{{ $d['name'] }}</td><td class="n">{{ $f($d['amount']) }}</td></tr>@endforeach</table></x-card>@endif
        @if ($on('payments') && count($m['payments']))<x-card title="Payments by method, {{ $n }} days" :pad="false"><table class="table">@foreach ($m['payments'] as $k => $v)<tr><td>{{ ucfirst(str_replace('_', ' ', $k)) }}</td><td class="n">{{ $f($v) }}</td></tr>@endforeach</table></x-card>@endif
    </div>
    @if (! collect(array_keys($boxes))->contains($on))<x-card class="mt-4"><x-empty>You have hidden every box. Use Customize to bring some back.</x-empty></x-card>@endif
</x-layouts.app>
