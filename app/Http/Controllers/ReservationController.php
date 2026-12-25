<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomType;
use App\Models\Stay;
use App\Services\AvailabilityService;
use App\Services\DomainException;
use App\Services\Payments\GatewayFactory;
use App\Services\RateService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReservationController extends Controller
{
    public const SOURCES = ['direct', 'walk_in', 'phone', 'email', 'website', 'corporate', 'agency', 'booking_com', 'expedia', 'airbnb', 'other'];

    public function __construct(private ReservationService $svc, private AvailabilityService $avail, private StayService $stays) {}

    public function rack(Request $r)
    {
        $p = $this->property();
        $days = in_array((int) $r->days, [1, 7, 14, 30, 60, 90]) ? (int) $r->days : 14;
        $from = $r->date('from')?->toDateString() ?? $p->today()->subDay()->toDateString();
        return view('app.rack', $this->avail->rack($p, $from, $days, $r->only('room_type_id', 'floor', 'status')) + ['p' => $p, 'from' => CarbonImmutable::parse($from), 'days' => $days, 'types' => RoomType::where('property_id', $p->id)->get(), 'floors' => Room::where('property_id', $p->id)->distinct()->pluck('floor')->filter()]);
    }

    /** Drag and drop. The server decides; the page only asks. */
    public function move(Request $r, ReservationRoom $line)
    {
        $d = $r->validate(['room_id' => $this->mine(Room::class), 'arrival' => 'nullable|date_format:Y-m-d']);
        $room = Room::findOrFail($d['room_id']);
        if ($line->status === 'in_house') {
            if ($room->id === $line->room_id) throw new DomainException('Drag to another room to move a guest in house.');
            $this->stays->transfer($line->stays()->where('status', 'active')->firstOrFail(), $room);
        } else {
            \Illuminate\Support\Facades\DB::transaction(function () use ($d, $line, $room) {
                if (! empty($d['arrival']) && $d['arrival'] !== $line->arrival->toDateString()) {
                    if ($line->reservation->rooms()->count() > 1) throw new DomainException('Change the dates of a group booking from its page.');
                    if ($line->room_id && $line->room_id !== $room->id) $this->svc->unassign($line);
                    $n = $line->arrival->diffInDays($line->departure);
                    $this->svc->changeDates($line->reservation, $d['arrival'], CarbonImmutable::parse($d['arrival'])->addDays((int) $n)->toDateString());
                    $line->refresh();
                }
                if ($line->room_id !== $room->id) $this->svc->assign($line, $room);
            }, 3);
        }
        return response()->json(['message' => 'Moved to room '.$room->number.'.']);
    }

    public function index(Request $r)
    {
        $q = Reservation::with('guest', 'property', 'rooms.room')->when($r->status, fn ($q, $v) => $q->where('status', $v))->when($r->source, fn ($q, $v) => $q->where('source', $v))
            ->when($r->from, fn ($q, $v) => $q->where('arrival', '>=', $v))->when($r->to, fn ($q, $v) => $q->where('arrival', '<=', $v))
            ->when($r->q, fn ($q, $v) => $q->where(fn ($q) => $q->where('reference', 'like', "%$v%")->orWhere('group_name', 'like', "%$v%")->orWhereHas('guest', fn ($q) => $q->whereRaw("concat(first_name,' ',last_name) like ?", ["%$v%"])->orWhere('phone', 'like', "%$v%"))));
        return view('app.reservations.index', ['rows' => $q->latest('id')->paginate(25)->withQueryString()]);
    }

    public function create(Request $r)
    {
        $p = $this->property();
        return view('app.reservations.create', ['p' => $p, 'types' => RoomType::where(['property_id' => $p->id, 'is_active' => true])->get(), 'plans' => RatePlan::where(['property_id' => $p->id, 'is_active' => true])->get(), 'companies' => Company::where('is_active', true)->orderBy('name')->get(), 'preset' => $r->only('room_type_id', 'room_id', 'arrival', 'guest_id') + ['arrival' => $p->today()->toDateString()]]);
    }

    /** Live price and availability while the form is being filled in. */
    public function quote(Request $r, RateService $rates)
    {
        $d = $r->validate(['arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival', 'rate_plan_id' => $this->mine(RatePlan::class, true), 'adults' => 'integer|min:1|max:20', 'children' => 'integer|min:0|max:20', 'currency' => $this->currencyRule(), 'promo_code' => 'nullable|string|max:30']);
        if (CarbonImmutable::parse($d['arrival'])->diffInDays($d['departure']) > 366) throw new DomainException('Stays are limited to 366 nights.');
        $p = $this->property();
        $plan = ! empty($d['rate_plan_id']) ? RatePlan::find($d['rate_plan_id']) : null;
        $out = [];
        foreach (RoomType::where(['property_id' => $p->id, 'is_active' => true])->get() as $t) {
            $row = ['id' => $t->id, 'name' => $t->name, 'free' => $this->avail->free($t, $d['arrival'], $d['departure']), 'rooms' => $this->avail->freeRooms($t, $d['arrival'], $d['departure'])->map(fn ($x) => ['id' => $x->id, 'number' => $x->number, 'status' => $x->status])];
            try {
                $q = $rates->quote($t, $plan, $d['arrival'], $d['departure'], (int) ($d['adults'] ?? 1), (int) ($d['children'] ?? 0), $d['currency'], $d['promo_code'] ?? null);
                $row += ['total' => Money::format($q['gross'], $q['currency']), 'nights' => $q['nights']];
            } catch (DomainException $e) { $row['error'] = $e->getMessage(); }
            $out[] = $row;
        }
        return response()->json($out);
    }

    public function store(Request $r)
    {
        $p = $this->property();
        $d = $r->validate(['guest_id' => $this->mine(Guest::class, true), 'first_name' => 'required_without:guest_id|nullable|string|max:80', 'last_name' => 'required_without:guest_id|nullable|string|max:80', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|string|max:30', 'nationality' => 'nullable|string|size:2',
            'arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival', 'rooms' => 'required|array|min:1|max:50', 'rooms.*.room_type_id' => $this->mine(RoomType::class), 'rooms.*.room_id' => $this->mine(Room::class, true), 'rooms.*.adults' => 'required|integer|min:1|max:20', 'rooms.*.children' => 'nullable|integer|min:0|max:20', 'rooms.*.extra_beds' => 'nullable|integer|min:0|max:4',
            'rate_plan_id' => $this->mine(RatePlan::class, true), 'company_id' => $this->mine(Company::class, true), 'currency' => $this->currencyRule(), 'status' => 'required|in:confirmed,tentative,hold,waitlist', 'source' => ['required', Rule::in(self::SOURCES)], 'group_name' => 'nullable|string|max:120', 'promo_code' => 'nullable|string|max:30', 'special_requests' => 'nullable|string|max:1000', 'idempotency_key' => 'required|string|max:80']);
        $guest = ! empty($d['guest_id']) ? Guest::find($d['guest_id']) : Guest::create(collect($d)->only('first_name', 'last_name', 'email', 'phone', 'nationality', 'company_id')->all());
        $res = $this->svc->create(['property_id' => $p->id, 'guest' => $guest, 'currency' => $d['currency']] + $d);
        return $this->ok("Reservation {$res->reference} saved.", route('app.reservations.show', $res));
    }

    public function show(Reservation $reservation)
    {
        $reservation->load('guest', 'company', 'property', 'ratePlan', 'rooms.roomType', 'rooms.room', 'rooms.stays.room', 'folio.lines', 'folio.payments', 'folio.invoices');
        return view('app.reservations.show', ['r' => $reservation, 'f' => $reservation->folio, 'fee' => $this->svc->cancellationFee($reservation), 'accounts' => BankAccount::where('is_active', true)->get(), 'online' => app(GatewayFactory::class)->tenantProviders(),
            'free' => $reservation->rooms->mapWithKeys(fn ($rr) => [$rr->id => in_array($rr->status, ['booked', 'in_house']) ? Room::where('property_id', $rr->property_id)->where('is_active', true)->whereIn('id', RoomType::where('property_id', $rr->property_id)->get()->flatMap(fn ($t) => $this->avail->freeRooms($t, max($rr->arrival->toDateString(), $reservation->property->today()->toDateString()), max($rr->departure->toDateString(), $rr->arrival->addDay()->toDateString()), $rr->id)->pluck('id')))->with('roomType')->orderBy('number')->get() : collect()])]);
    }

    public function act(Request $r, Reservation $reservation, string $action)
    {
        switch ($action) {
            case 'confirm': $this->svc->confirm($reservation); return $this->ok('Reservation confirmed.');
            case 'dates':
                $d = $r->validate(['arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival']);
                $this->svc->changeDates($reservation, $d['arrival'], $d['departure']);
                return $this->ok('Dates changed.');
            case 'cancel':
                $d = $r->validate(['reason' => 'required|string|max:250']);
                $this->svc->cancel($reservation, $d['reason'], waiveFee: $r->boolean('waive') && $r->user()->allowed('reservations.delete'));
                return $this->ok('Reservation cancelled.');
            case 'no-show':
                if ($reservation->arrival->toDateString() >= $reservation->property->today()->toDateString()) throw new DomainException('Wait until the arrival day has passed.');
                $this->svc->cancel($reservation, 'Did not arrive', 'no_show');
                return $this->ok('Marked as no-show.');
        }
        abort(404);
    }

    public function assign(Request $r, ReservationRoom $line)
    {
        $d = $r->validate(['room_id' => $this->mine(Room::class, true)]);
        empty($d['room_id']) ? $this->svc->unassign($line) : $this->svc->assign($line, Room::findOrFail($d['room_id']));
        return $this->ok('Room assignment saved.');
    }

    // ---- Front desk ----

    public function desk()
    {
        $p = $this->property();
        $t = $p->today()->toDateString();
        return view('app.desk', ['p' => $p, 'today' => $t, 'arrivals' => ReservationRoom::with('reservation.guest', 'roomType', 'room')->where(['property_id' => $p->id, 'status' => 'booked'])->where('arrival', '<=', $t)->whereHas('reservation', fn ($q) => $q->whereIn('status', ['confirmed', 'checked_in']))->orderBy('arrival')->get(),
            'inhouse' => Stay::with('guest', 'room', 'reservationRoom', 'reservation', 'folio.lines', 'folio.payments')->where(['property_id' => $p->id, 'status' => 'active'])->get()->sortBy('reservationRoom.departure'), 'rooms' => Room::with('roomType')->where(['property_id' => $p->id, 'is_active' => true])->orderByRaw('length(number), number')->get(),
            'requests' => \App\Models\ServiceRequest::with('room')->where('property_id', $p->id)->whereIn('status', ['new', 'assigned', 'in_progress'])->latest()->limit(8)->get()]);
    }

    public function checkIn(Request $r, ReservationRoom $line)
    {
        $d = $r->validate(['room_id' => $this->mine(Room::class, true), 'id_type' => 'nullable|in:passport,national_id,driving_licence,residence_permit', 'id_number' => 'nullable|string|max:60']);
        if (! empty($d['id_number'])) $line->reservation->guest->update(['id_type' => $d['id_type'] ?? 'passport', 'id_number' => $d['id_number']]);
        $s = $this->stays->checkIn($line, ! empty($d['room_id']) ? Room::findOrFail($d['room_id']) : null);
        return $this->ok("Checked in to room {$s->room->number}. Room service PIN: {$s->pin}");
    }

    public function stay(Request $r, Stay $stay, string $action)
    {
        switch ($action) {
            case 'prepare': $this->stays->prepareCheckout($stay, $r->boolean('waive_late')); return $this->ok('Folio is up to date. Settle the balance, then check out.');
            case 'checkout': $this->stays->checkOut($stay, $r->boolean('bill_company'), $r->boolean('waive_late')); return $this->ok("Room {$stay->room->number} checked out and sent to housekeeping.");
            case 'transfer': $r->validate(['room_id' => $this->mine(Room::class)]); $this->stays->transfer($stay, Room::findOrFail($r->room_id)); return $this->ok("Moved to room {$stay->room->number}.");
            case 'revoke': $stay->sessions()->whereNull('revoked_at')->update(['revoked_at' => now()]); $stay->update(['pin' => (string) random_int(100000, 999999)]); return $this->ok("Phones signed out. New PIN: {$stay->pin}");
        }
        abort(404);
    }

    public function block(Request $r)
    {
        $d = $r->validate(['room_id' => $this->mine(Room::class), 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after:starts_on', 'reason' => 'required|string|max:200']);
        $this->avail->block(Room::findOrFail($d['room_id']), $d['starts_on'], $d['ends_on'], $d['reason']);
        return $this->ok('Room blocked.');
    }

    public function unblock(RoomBlock $block)
    {
        abort_unless(Room::whereKey($block->room_id)->exists(), 404);
        if ($block->maintenance_request_id) throw new DomainException('This block ends when the maintenance work is approved.');
        $this->avail->unblock($block);
        return $this->ok('Block removed.');
    }
}
