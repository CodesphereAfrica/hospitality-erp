<?php

namespace App\Services;

use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Stay;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class StayService
{
    public function __construct(private ReservationService $reservations, private FolioService $folios, private AvailabilityService $availability, private InvoiceService $invoices, private LoyaltyService $loyalty, private AutomationService $automation) {}

    public function checkIn(ReservationRoom $rr, ?Room $room = null, ?Guest $guest = null): Stay
    {
        $stay = DB::transaction(function () use ($rr, $room, $guest) {
            $r = Reservation::lockForUpdate()->findOrFail($rr->reservation_id);
            $rr = ReservationRoom::lockForUpdate()->findOrFail($rr->id);
            if (! in_array($r->status, ['confirmed', 'checked_in']) || $rr->status !== 'booked') throw new DomainException('Only a confirmed booking can be checked in.');
            $p = $r->property;
            $today = $p->today()->toDateString();
            if ($rr->arrival->toDateString() > $today) throw new DomainException("This booking starts on {$rr->arrival->toDateString()}. Change the dates first.");
            if ($rr->departure->toDateString() <= $today && $rr->arrival->toDateString() !== $today) throw new DomainException('This booking has already ended.');
            if ($room && $room->id !== $rr->room_id) $this->reservations->assign($rr, $room);
            $rr->refresh();
            $room = $rr->room ?? throw new DomainException('Choose a room first.');
            $room = Room::lockForUpdate()->findOrFail($room->id);
            if ($room->status !== 'ready') throw new DomainException("Room {$room->number} is not ready (it is {$room->status}).");
            $guest ??= $r->guest;
            if ($p->tenant_id && \App\Support\Tenancy::current()->tenant()->setting('require_id', false) && ! $guest->id_number) throw new DomainException('Record the guest\'s identity document before check-in.');
            $stay = Stay::create(['property_id' => $p->id, 'reservation_id' => $r->id, 'reservation_room_id' => $rr->id, 'room_id' => $room->id, 'guest_id' => $guest->id, 'folio_id' => $r->folio->id, 'pin' => (string) random_int(100000, 999999),
                'checked_in_at' => now(), 'expires_at' => $p->at($rr->departure, $p->check_out_time)->addMinutes($p->grace_minutes)]);
            $rr->update(['status' => 'in_house']);
            $room->update(['status' => 'occupied']);
            if ($r->status !== 'checked_in') $r->update(['status' => 'checked_in']);
            $this->folios->applyDeposits($r->folio);
            if (Money::cmp($p->early_checkin_fee, 0) > 0 && $rr->arrival->toDateString() === $today && now()->lt($p->at($today, $p->check_in_time))) {
                $this->folios->charge($r->folio, 'fee', 'Early check-in', app(FxService::class)->convert($p->early_checkin_fee, $p->currency, $r->currency), dedupe: "early:{$stay->id}");
            }
            return $stay;
        }, 3);
        $this->automation->fire('stay.checked_in', $stay->reservation, "stay:{$stay->id}", ['pin' => $stay->pin, 'room' => $stay->room->number]);
        return $stay;
    }

    /** Post every night up to (not including) $before. Safe to run repeatedly. */
    public function postNights(Stay $stay, string $before): void
    {
        foreach ($stay->reservationRoom->nightly as $night => $rate) {
            if ($night >= $before || $night >= $stay->reservationRoom->departure->toDateString()) continue;
            $this->folios->charge($stay->folio, 'accommodation', "Room {$stay->room->number}, night of $night", $rate, date: $night, dedupe: "night:{$stay->reservation_room_id}:$night");
        }
    }

    /** Bring the folio up to date so staff see the real balance before the guest pays. */
    public function prepareCheckout(Stay $stay, bool $waiveLateFee = false): void
    {
        DB::transaction(function () use ($stay, $waiveLateFee) {
            if ($stay->status !== 'active') throw new DomainException('This stay is already closed.');
            $p = $stay->property;
            $today = $p->today()->toDateString();
            $rr = $stay->reservationRoom;
            $end = max($today, \Carbon\CarbonImmutable::parse($rr->arrival)->addDay()->toDateString()); // at least one night
            if ($end < $rr->departure->toDateString()) {
                $this->availability->lockTypes([$stay->room->room_type_id]);
                $this->availability->release('stay', $rr->id, $end);
                $rr->update(['departure' => $end, 'nightly' => array_filter($rr->nightly, fn ($n) => $n < $end, ARRAY_FILTER_USE_KEY)]);
                $stay->reservation->update(['departure' => $stay->reservation->rooms()->whereIn('status', ['booked', 'in_house', 'departed'])->max('departure')]);
                $this->reservations->retotal($stay->reservation);
            }
            $this->postNights($stay->fresh(), $end);
            $due = $p->at($rr->departure, $p->check_out_time)->addMinutes($p->grace_minutes);
            if (! $waiveLateFee && Money::cmp($p->late_checkout_fee, 0) > 0 && now()->gt($due)) {
                $this->folios->charge($stay->folio, 'fee', 'Late check-out', app(FxService::class)->convert($p->late_checkout_fee, $p->currency, $stay->folio->currency), dedupe: "late:{$stay->id}");
            }
            if ($stay->room->status === 'occupied') $stay->room->update(['status' => 'checkout']);
        }, 3);
        $stay->refresh();
    }

    public function checkOut(Stay $stay, bool $billCompany = false, bool $waiveLateFee = false): void
    {
        $this->prepareCheckout($stay, $waiveLateFee);
        DB::transaction(function () use ($stay, $billCompany) {
            $s = Stay::lockForUpdate()->findOrFail($stay->id);
            if ($s->status !== 'active') throw new DomainException('This stay is already closed.');
            $last = ! Stay::where('reservation_id', $s->reservation_id)->where('status', 'active')->where('id', '!=', $s->id)->exists()
                && ! ReservationRoom::where('reservation_id', $s->reservation_id)->where('status', 'booked')->exists();
            if ($last) {
                $this->invoices->issue($s->folio, onlyIfCharges: true);
                $this->folios->close($s->folio, $billCompany);
                $s->reservation->update(['status' => 'checked_out']);
            }
            $s->update(['status' => 'closed', 'checked_out_at' => now(), 'pin' => null]);
            $s->sessions()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $s->reservationRoom->update(['status' => 'departed']);
            $this->toHousekeeping($s->room, 'departure');
            if ($last) $this->loyalty->earn($s->folio);
        }, 3);
        $stay->refresh();
        $this->automation->fire('stay.checked_out', $stay->reservation, "stay:{$stay->id}");
    }

    public function transfer(Stay $stay, Room $to): void
    {
        DB::transaction(function () use ($stay, $to) {
            if ($stay->status !== 'active') throw new DomainException('This stay is closed.');
            $to = Room::lockForUpdate()->findOrFail($to->id);
            if ($to->status !== 'ready') throw new DomainException("Room {$to->number} is not ready.");
            $old = $stay->room;
            $this->reservations->assign($stay->reservationRoom, $to);
            $stay->update(['room_id' => $to->id]);
            $to->update(['status' => 'occupied']);
            $this->toHousekeeping($old, 'departure');
        }, 3);
        $stay->refresh();
    }

    public function toHousekeeping(Room $room, string $kind): HousekeepingTask
    {
        $room->update(['status' => 'dirty']);
        return HousekeepingTask::create(['property_id' => $room->property_id, 'room_id' => $room->id, 'kind' => $kind,
            'checklist' => array_map(fn ($x) => ['item' => $x, 'done' => false], ['Change linen', 'Clean bathroom', 'Replace towels and toiletries', 'Dust and vacuum', 'Check minibar and amenities', 'Check lights, taps and AC'])]);
    }
}
