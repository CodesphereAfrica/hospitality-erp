<?php

namespace App\Http\Controllers;

use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\RoomType;
use App\Services\AvailabilityService;
use App\Services\RateService;
use App\Services\ReservationService;
use Illuminate\Http\Request;

class ApiController extends Controller
{
    private function need(Request $r, string $perm): void { abort_unless($r->user()->allowed($perm), 403); }

    private function shape(Reservation $r): array
    {
        return ['id' => $r->id, 'reference' => $r->reference, 'status' => $r->status, 'property_id' => $r->property_id, 'arrival' => $r->arrival->toDateString(), 'departure' => $r->departure->toDateString(), 'adults' => $r->adults, 'children' => $r->children, 'currency' => $r->currency, 'net' => $r->net, 'tax' => $r->tax, 'total' => $r->total, 'source' => $r->source, 'guest' => ['first_name' => $r->guest->first_name, 'last_name' => $r->guest->last_name, 'email' => $r->guest->email, 'phone' => $r->guest->phone], 'rooms' => $r->rooms->map(fn ($x) => ['room_type_id' => $x->room_type_id, 'room' => $x->room?->number, 'status' => $x->status])];
    }

    public function properties(Request $r) { $this->need($r, 'rooms.view'); return response()->json(['data' => Property::with('roomTypes')->where('is_active', true)->get()->map(fn ($p) => $p->only('id', 'name', 'code', 'currency', 'timezone') + ['room_types' => $p->roomTypes->map->only('id', 'name', 'code', 'base_rate', 'max_occupancy')])]); }

    public function availability(Request $r, AvailabilityService $a, RateService $rates)
    {
        $this->need($r, 'reservations.view');
        $d = $r->validate(['room_type_id' => $this->mine(RoomType::class), 'arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival', 'rate_plan_id' => $this->mine(RatePlan::class, true), 'adults' => 'integer|min:1|max:20']);
        abort_if(\Carbon\Carbon::parse($d['arrival'])->diffInDays($d['departure']) > 92, 422, 'Ask for at most 92 nights.');
        $t = RoomType::find($d['room_type_id']);
        return response()->json(['per_night' => $a->perNight($t, $d['arrival'], $d['departure']), 'available' => $a->free($t, $d['arrival'], $d['departure']), 'quote' => $rates->quote($t, isset($d['rate_plan_id']) ? RatePlan::find($d['rate_plan_id']) : null, $d['arrival'], $d['departure'], (int) ($d['adults'] ?? 1))]);
    }

    public function index(Request $r) { $this->need($r, 'reservations.view'); $p = Reservation::with('guest', 'rooms.room')->when($r->updated_since, fn ($q, $v) => $q->where('updated_at', '>=', $v))->orderBy('id')->paginate(50); return response()->json(['data' => collect($p->items())->map(fn ($x) => $this->shape($x)), 'next_page' => $p->hasMorePages() ? $p->currentPage() + 1 : null]); }
    public function show(Request $r, Reservation $reservation) { $this->need($r, 'reservations.view'); return response()->json(['data' => $this->shape($reservation->load('guest', 'rooms.room'))]); }

    public function store(Request $r, ReservationService $svc)
    {
        $this->need($r, 'reservations.manage');
        $d = $r->validate(['property_id' => $this->mine(Property::class), 'arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival', 'rooms' => 'required|array|min:1|max:20', 'rooms.*.room_type_id' => $this->mine(RoomType::class), 'rooms.*.adults' => 'required|integer|min:1|max:20', 'rooms.*.children' => 'nullable|integer|min:0', 'rate_plan_id' => $this->mine(RatePlan::class, true), 'source' => 'nullable|string|max:40', 'guest.first_name' => 'required|string|max:80', 'guest.last_name' => 'required|string|max:80', 'guest.email' => 'nullable|email', 'guest.phone' => 'nullable|string|max:30']);
        $key = $r->header('Idempotency-Key');
        abort_unless($key && strlen($key) <= 70, 422, 'Send an Idempotency-Key header so a retry cannot book twice.');
        if ($old = Reservation::where('idempotency_key', "api:$key")->first()) return response()->json(['data' => $this->shape($old)]);
        $res = $svc->create(['guest' => Guest::create($d['guest']), 'idempotency_key' => "api:$key", 'source' => $d['source'] ?? 'api'] + $d);
        return response()->json(['data' => $this->shape($res)], 201);
    }

    public function cancel(Request $r, Reservation $reservation, ReservationService $svc) { $this->need($r, 'reservations.manage'); $svc->cancel($reservation, $r->input('reason', 'Cancelled through the API')); return response()->json(['data' => $this->shape($reservation->refresh())]); }
}
