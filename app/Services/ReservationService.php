<?php

namespace App\Services;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Support\Money;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

class ReservationService
{
    public function __construct(private AvailabilityService $availability, private RateService $rates, private TaxService $tax, private FolioService $folios, private SubscriptionService $subscriptions, private AutomationService $automation) {}

    /**
     * @param array $d property_id, guest (Guest), arrival, departure, rooms[{room_type_id, room_id?, adults, children, extra_beds?}],
     *                 rate_plan_id?, currency?, status?, source?, promo_code?, idempotency_key? ...
     */
    public function create(array $d): Reservation
    {
        if (! empty($d['idempotency_key']) && ($old = Reservation::where('idempotency_key', $d['idempotency_key'])->first())) return $old;
        $property = Property::findOrFail($d['property_id']);
        if ($d['arrival'] < $property->today()->toDateString()) throw new DomainException('Arrival cannot be in the past.');
        $plan = ! empty($d['rate_plan_id']) ? RatePlan::where('property_id', $property->id)->findOrFail($d['rate_plan_id']) : null;
        if ($plan?->company_id && $plan->company_id != ($d['company_id'] ?? null)) throw new DomainException('This negotiated rate belongs to another company.');
        $currency = $d['currency'] ?? $property->currency;
        $status = $d['status'] ?? 'confirmed';
        $this->subscriptions->assertLimit('reservations_month');

        $r = DB::transaction(function () use ($d, $property, $plan, $currency, $status) {
            $types = array_column($d['rooms'], 'room_type_id');
            $this->availability->lockTypes($types);
            $need = array_count_values($types);
            $quotes = [];
            foreach ($d['rooms'] as $i => $rm) {
                $type = RoomType::where('property_id', $property->id)->where('is_active', true)->findOrFail($rm['room_type_id']);
                $quotes[$i] = $this->rates->quote($type, $plan, $d['arrival'], $d['departure'], (int) ($rm['adults'] ?? 1), (int) ($rm['children'] ?? 0), $currency, $d['promo_code'] ?? null, (int) ($rm['extra_beds'] ?? 0));
                if (isset($need[$type->id]) && $status !== 'waitlist') {
                    $this->availability->assertFree($type, $d['arrival'], $d['departure'], $need[$type->id]);
                    unset($need[$type->id]);
                }
            }
            $total = Money::sum($quotes, 'gross');
            $r = Reservation::create([
                'property_id' => $property->id, 'guest_id' => $d['guest']->id, 'company_id' => $d['company_id'] ?? null, 'rate_plan_id' => $plan?->id,
                'reference' => Sequence::next('reservation', Sequence::prefix('reservation', 'BK')), 'status' => $status, 'source' => $d['source'] ?? 'direct',
                'group_name' => $d['group_name'] ?? null, 'arrival' => $d['arrival'], 'departure' => $d['departure'],
                'adults' => array_sum(array_map(fn ($x) => (int) ($x['adults'] ?? 1), $d['rooms'])), 'children' => array_sum(array_map(fn ($x) => (int) ($x['children'] ?? 0), $d['rooms'])),
                'currency' => $currency, 'net' => Money::sum($quotes, 'net'), 'tax' => Money::sum($quotes, 'tax'), 'total' => $total,
                'deposit_required' => $plan ? Money::round(Money::pct($total, $plan->deposit_percent), $currency) : 0,
                'promo_code' => $quotes[0]['promo'] ?? null, 'special_requests' => $d['special_requests'] ?? null,
                'hold_expires_at' => $status === 'hold' ? now()->addMinutes($d['hold_minutes'] ?? $property->hold_minutes) : null,
                'policy' => $plan ? $plan->only('name', 'is_refundable', 'free_cancel_hours', 'cancel_fee_percent', 'deposit_percent') : ['name' => 'Standard', 'is_refundable' => true, 'free_cancel_hours' => 24, 'cancel_fee_percent' => 0],
                'created_by' => auth('web')->id(), 'idempotency_key' => $d['idempotency_key'] ?? null,
            ]);
            if ($r->promo_code) DB::table('promo_codes')->where(['tenant_id' => $r->tenant_id, 'code' => $r->promo_code])->increment('uses');
            foreach ($d['rooms'] as $i => $rm) {
                $rr = $r->rooms()->create([
                    'property_id' => $property->id, 'room_type_id' => $rm['room_type_id'], 'arrival' => $d['arrival'], 'departure' => $d['departure'],
                    'adults' => $rm['adults'] ?? 1, 'children' => $rm['children'] ?? 0, 'status' => $status === 'waitlist' ? 'waitlist' : 'booked',
                    'nightly' => array_map(fn ($n) => $n['rate'], $quotes[$i]['nights']),
                ]);
                if (! empty($rm['room_id']) && $status !== 'waitlist') $this->assign($rr, Room::findOrFail($rm['room_id']));
            }
            Folio::create(['property_id' => $property->id, 'reservation_id' => $r->id, 'guest_id' => $r->guest_id, 'company_id' => $r->company_id, 'number' => Sequence::next('folio', 'F'), 'currency' => $currency]);
            return $r;
        }, 3);
        if ($status === 'confirmed') $this->automation->fire('reservation.confirmed', $r);
        return $r;
    }

    public function assign(ReservationRoom $rr, Room $room): void
    {
        if ($room->property_id !== $rr->property_id) throw new DomainException('That room is in another property.');
        if (! $room->is_active) throw new DomainException('That room is deactivated.');
        DB::transaction(function () use ($rr, $room) {
            $this->availability->lockTypes([$rr->room_type_id, $room->room_type_id]);
            $rr = ReservationRoom::lockForUpdate()->findOrFail($rr->id);
            if (! in_array($rr->status, ['booked', 'in_house'])) throw new DomainException('This booking no longer holds a room.');
            $start = $rr->status === 'in_house' ? max($rr->arrival->toDateString(), $rr->property->today()->toDateString()) : $rr->arrival->toDateString();
            if ($start < $rr->departure->toDateString()) {
                $this->availability->assertFree($room->roomType, $start, $rr->departure->toDateString(), 1, $rr->id);
                $this->availability->release('stay', $rr->id, $start);
                $this->availability->occupy($room, $start, $rr->departure->toDateString(), 'stay', $rr->id);
            }
            $rr->update(['room_id' => $room->id, 'room_type_id' => $rr->status === 'in_house' ? $rr->room_type_id : $room->room_type_id]);
        }, 3);
        $rr->refresh();
    }

    public function unassign(ReservationRoom $rr): void
    {
        if ($rr->status !== 'booked') throw new DomainException('Only a booking that has not arrived can be unassigned.');
        DB::transaction(function () use ($rr) {
            $this->availability->lockTypes([$rr->room_type_id]);
            $this->availability->release('stay', $rr->id);
            $rr->update(['room_id' => null]);
        }, 3);
    }

    public function confirm(Reservation $r): void
    {
        DB::transaction(function () use ($r) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if ($r->status === 'confirmed') return;
            if (! in_array($r->status, ['hold', 'tentative', 'waitlist', 'expired'])) throw new DomainException("A {$r->status} reservation cannot be confirmed.");
            if (in_array($r->status, ['waitlist', 'expired'])) {
                $this->availability->lockTypes($r->rooms->pluck('room_type_id')->all());
                foreach ($r->rooms->groupBy('room_type_id') as $id => $g) $this->availability->assertFree(RoomType::findOrFail($id), $r->arrival->toDateString(), $r->departure->toDateString(), $g->count());
                foreach ($r->rooms as $rr) $rr->update(['status' => 'booked', 'room_id' => null]);
            }
            $r->update(['status' => 'confirmed', 'hold_expires_at' => null]);
        }, 3);
        $r->refresh();
        $this->automation->fire('reservation.confirmed', $r);
    }

    /** Change dates before arrival or extend/shorten a stay in house. Nights already priced keep their rate. */
    public function changeDates(Reservation $r, string $arrival, string $departure): void
    {
        DB::transaction(function () use ($r, $arrival, $departure) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, Reservation::LIVE)) throw new DomainException('This reservation can no longer be changed.');
            $today = $r->property->today()->toDateString();
            if ($r->status === 'checked_in' && $arrival !== $r->arrival->toDateString()) throw new DomainException('Arrival cannot change after check-in.');
            if ($departure <= $arrival || $departure < $today || ($r->status !== 'checked_in' && $arrival < $today)) throw new DomainException('Choose valid future dates.');
            $rooms = $r->rooms()->whereIn('status', ['booked', 'in_house'])->get();
            $this->availability->lockTypes($rooms->pluck('room_type_id')->merge(Room::whereIn('id', $rooms->pluck('room_id')->filter())->pluck('room_type_id'))->all());
            foreach ($rooms as $rr) {
                $type = $rr->room ? $rr->room->roomType : $rr->roomType;
                $this->availability->assertFree($type, $arrival, $departure, 1, $rr->id);
                $nightly = [];
                $new = array_diff(AvailabilityService::nights($arrival, $departure), array_keys($rr->nightly));
                $q = $new ? $this->rates->quote($rr->roomType, null, $arrival, $departure, $rr->adults, $rr->children, $r->currency) : null;
                $plan = $r->ratePlan;
                if ($new && $plan?->is_active) $q = $this->rates->quote($rr->roomType, $plan, $arrival, $departure, $rr->adults, $rr->children, $r->currency);
                foreach (AvailabilityService::nights($arrival, $departure) as $n) $nightly[$n] = $rr->nightly[$n] ?? $q['nights'][$n]['rate'];
                if ($rr->room) {
                    $from = $rr->status === 'in_house' ? $today : null;
                    $this->availability->release('stay', $rr->id, $from);
                    $start = $from ? max($from, $arrival) : $arrival;
                    if ($start < $departure) $this->availability->occupy($rr->room, $start, $departure, 'stay', $rr->id);
                }
                $rr->update(['arrival' => $arrival, 'departure' => $departure, 'nightly' => $nightly]);
                $rr->stays()->where('status', 'active')->get()->each->update(['expires_at' => $r->property->at($departure, $r->property->check_out_time)->addMinutes($r->property->grace_minutes)]);
            }
            $r->update(['arrival' => $arrival, 'departure' => $departure]);
            $this->retotal($r);
        }, 3);
        $r->refresh();
    }

    public function retotal(Reservation $r): void
    {
        $t = ['net' => '0', 'tax' => '0', 'gross' => '0'];
        foreach ($r->rooms()->where('status', '!=', 'released')->get() as $rr) foreach ($rr->nightly as $n => $rate) {
            $s = $this->tax->split($rate, $r->currency, 'accommodation', $n);
            foreach ($t as $k => $v) $t[$k] = Money::add($v, $s[$k]);
        }
        $r->update(['net' => $t['net'], 'tax' => $t['tax'], 'total' => $t['gross']]);
    }

    /** What cancelling now costs under the policy captured when the booking was made. */
    public function cancellationFee(Reservation $r): string
    {
        $p = $r->policy ?? [];
        if (in_array($r->status, ['hold', 'tentative', 'waitlist'])) return '0';
        if (! ($p['is_refundable'] ?? true)) return Money::round($r->total, $r->currency);
        $deadline = $r->property->at($r->arrival, $r->property->check_in_time)->subHours((int) ($p['free_cancel_hours'] ?? 24));
        return now()->lte($deadline) ? '0' : Money::round(Money::pct($r->total, $p['cancel_fee_percent'] ?? 0), $r->currency);
    }

    public function cancel(Reservation $r, string $reason, string $status = 'cancelled', bool $waiveFee = false): void
    {
        DB::transaction(function () use ($r, $reason, $status, $waiveFee) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['hold', 'tentative', 'confirmed', 'waitlist'])) throw new DomainException("A {$r->status} reservation cannot be cancelled.");
            $fee = $waiveFee || $status === 'expired' ? '0' : ($status === 'no_show' && ! ($r->policy['is_refundable'] ?? true) ? Money::round($r->total, $r->currency) : $this->cancellationFee($r));
            $this->availability->lockTypes($r->rooms->pluck('room_type_id')->all());
            foreach ($r->rooms as $rr) {
                $this->availability->release('stay', $rr->id);
                $rr->update(['status' => 'released']);
            }
            $r->update(['status' => $status, 'cancel_reason' => $reason, 'cancelled_at' => now(), 'hold_expires_at' => null]);
            if (Money::cmp($fee, 0) > 0) {
                $this->folios->charge($r->folio, 'fee', $status === 'no_show' ? 'No-show fee' : 'Cancellation fee', $fee, dedupe: "cancel-fee:{$r->id}");
                $this->folios->applyDeposits($r->folio);
            }
        }, 3);
        $r->refresh();
        if (in_array($status, ['cancelled', 'no_show'])) $this->automation->fire("reservation.$status", $r);
    }
}
