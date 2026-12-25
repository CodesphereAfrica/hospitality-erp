<?php

namespace App\Services;

use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\RateRule;
use App\Models\RoomType;
use App\Support\Money;
use Carbon\CarbonImmutable;

class RateService
{
    public function __construct(private AvailabilityService $availability, private FxService $fx, private TaxService $tax) {}

    /**
     * Price each night. Returns the rate and the reasons behind it, so staff can explain any price.
     * Only approved rules apply; negotiated company plans ignore demand and season rules.
     */
    public function quote(RoomType $type, ?RatePlan $plan, string $from, string $to, int $adults = 1, int $children = 0, ?string $currency = null, ?string $promo = null, int $extraBeds = 0): array
    {
        $property = $type->property;
        $currency ??= $property->currency;
        $nights = AvailabilityService::nights($from, $to);
        if (! $nights) throw new DomainException('Departure must be after arrival.');
        $this->checkPlan($plan, $type, $from, count($nights));
        if ($adults > $type->max_adults + $extraBeds || $children > $type->max_children + $extraBeds || $adults + $children > $type->max_occupancy + $extraBeds) {
            throw new DomainException("{$type->name} does not fit $adults adults and $children children.");
        }
        $rules = $plan?->company_id ? collect() : RateRule::where('property_id', $property->id)->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('room_type_id')->orWhere('room_type_id', $type->id))
            ->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)->orderBy('priority')->orderBy('id')->get();
        $code = $promo ? $this->promo($promo) : null;
        $advance = (int) $property->today()->diffInDays(CarbonImmutable::parse($from), false);
        $rows = [];
        foreach ($nights as $n) {
            $rate = $type->base_rate;
            $why = ["Base rate ".Money::format($rate, $property->currency)];
            foreach ($rules as $r) {
                if ($r->starts_on->toDateString() > $n || $r->ends_on->toDateString() < $n) continue;
                if ($r->weekdays && ! in_array(CarbonImmutable::parse($n)->dayOfWeekIso, array_map('intval', $r->weekdays), true)) continue;
                if ($r->min_advance_days !== null && $advance < $r->min_advance_days) continue;
                if ($r->max_advance_days !== null && $advance > $r->max_advance_days) continue;
                if ($r->min_occupancy !== null && $this->availability->occupancy($property->id, $n) < (float) $r->min_occupancy) continue;
                if ($r->min_stay && count($nights) < $r->min_stay) throw new DomainException("{$r->name} requires at least {$r->min_stay} nights.");
                $rate = $this->adjust($rate, $r->adjust_type, $r->adjust_value);
                $why[] = "{$r->name}: ".$this->describe($r->adjust_type, $r->adjust_value);
            }
            if ($plan) {
                $rate = $this->adjust($rate, $plan->adjust_type, $plan->adjust_value);
                $why[] = "{$plan->name}: ".$this->describe($plan->adjust_type, $plan->adjust_value);
            }
            if ($extraBeds) {
                $rate = Money::add($rate, Money::mul($type->extra_bed_rate, $extraBeds));
                $why[] = "$extraBeds extra bed(s)";
            }
            if ($code) {
                $rate = Money::sub($rate, Money::pct($rate, $code->percent));
                $why[] = "Promo {$code->code}: -".(float) $code->percent.'%';
            }
            if (Money::cmp($rate, 0) < 0) $rate = '0';
            $rows[$n] = ['rate' => $this->fx->convert($rate, $property->currency, $currency), 'why' => $why];
        }
        $totals = ['net' => '0', 'tax' => '0', 'gross' => '0'];
        foreach ($rows as $n => $r) {
            $s = $this->tax->split($r['rate'], $currency, 'accommodation', $n);
            foreach ($totals as $k => $v) $totals[$k] = Money::add($v, $s[$k]);
            $taxes[] = $s['taxes'];
        }
        return ['nights' => $rows, 'currency' => $currency, 'taxes' => TaxService::merge($taxes), 'promo' => $code?->code] + $totals;
    }

    public function checkPlan(?RatePlan $plan, RoomType $type, string $from, int $nights): void
    {
        if (! $plan) return;
        if (! $plan->is_active || $plan->property_id !== $type->property_id) throw new DomainException('This rate plan is not available here.');
        $advance = (int) $type->property->today()->diffInDays(CarbonImmutable::parse($from), false);
        if ($nights < $plan->min_stay) throw new DomainException("{$plan->name} requires at least {$plan->min_stay} nights.");
        if ($plan->max_stay && $nights > $plan->max_stay) throw new DomainException("{$plan->name} allows at most {$plan->max_stay} nights.");
        if ($advance < $plan->min_advance_days) throw new DomainException("{$plan->name} must be booked {$plan->min_advance_days} days ahead.");
        if ($plan->max_advance_days !== null && $advance > $plan->max_advance_days) throw new DomainException("{$plan->name} opens {$plan->max_advance_days} days before arrival.");
    }

    private function promo(string $code): PromoCode
    {
        $p = PromoCode::where('code', strtoupper(trim($code)))->where('is_active', true)->first();
        $today = now()->toDateString();
        if (! $p || ($p->starts_on && $p->starts_on->toDateString() > $today) || ($p->ends_on && $p->ends_on->toDateString() < $today) || ($p->max_uses !== null && $p->uses >= $p->max_uses)) {
            throw new DomainException('This promo code is not valid.');
        }
        return $p;
    }

    private function adjust(mixed $rate, string $type, mixed $v): string
    {
        return match ($type) { 'percent' => Money::add($rate, Money::pct($rate, $v)), 'fixed' => Money::add($rate, $v), 'set' => (string) $v };
    }

    private function describe(string $type, mixed $v): string
    {
        $n = (float) $v;
        return match ($type) { 'percent' => sprintf('%+g%%', $n), 'fixed' => sprintf('%+g', $n), 'set' => "set to $n" };
    }
}
