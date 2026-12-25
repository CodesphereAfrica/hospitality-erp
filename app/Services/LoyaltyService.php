<?php

namespace App\Services;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\LoyaltyTier;
use App\Models\LoyaltyTransaction;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

class LoyaltyService
{
    public function __construct(private FxService $fx) {}

    public static function tier(Guest $g): ?LoyaltyTier
    {
        return LoyaltyTier::where('min_points', '<=', $g->lifetime_points)->orderByDesc('min_points')->first();
    }

    public function earn(Folio $f): void
    {
        $per = Tenancy::current()->tenant()->setting('loyalty_spend_per_point', 0);
        $g = $f->guest;
        $stays = $g->stays()->where('status', 'closed')->count();
        if (in_array($g->classification, ['new', 'returning', 'regular'])) $g->update(['classification' => $stays >= 5 ? 'regular' : ($stays >= 2 ? 'returning' : 'new')]);
        if (Money::cmp($per, 0) <= 0) return;
        [$base] = $this->fx->toBase($f->lines()->sum('net'), $f->currency);
        $pts = (int) floor((float) Money::mul(Money::div($base, $per), self::tier($g)?->multiplier ?? 1));
        if ($pts > 0) $this->add($g, $pts, "Stay on folio {$f->number}", "earn:{$f->id}");
    }

    public function add(Guest $g, int $points, string $reason, ?string $dedupe = null): void
    {
        DB::transaction(function () use ($g, $points, $reason, $dedupe) {
            $g = Guest::lockForUpdate()->findOrFail($g->id);
            if ($dedupe && LoyaltyTransaction::where('dedupe_key', $dedupe)->exists()) return;
            if ($g->loyalty_points + $points < 0) throw new DomainException('Not enough points.');
            $months = (int) Tenancy::current()->tenant()->setting('loyalty_expiry_months', 24);
            LoyaltyTransaction::create(['guest_id' => $g->id, 'points' => $points, 'reason' => $reason, 'dedupe_key' => $dedupe, 'expires_on' => $points > 0 && $months ? now()->addMonths($months)->toDateString() : null]);
            $g->update(['loyalty_points' => $g->loyalty_points + $points, 'lifetime_points' => $g->lifetime_points + max(0, $points)]);
        });
        $g->refresh();
    }

    /** Points become a discount line on an open folio. */
    public function redeem(Folio $f, int $points): void
    {
        $value = Tenancy::current()->tenant()->setting('loyalty_point_value', 0);
        if ($points <= 0 || Money::cmp($value, 0) <= 0) throw new DomainException('Point redemption is not set up.');
        $amount = $this->fx->convert(Money::mul($points, $value), Tenancy::current()->tenant()->currency, $f->currency);
        if (Money::cmp($amount, $f->balance()) > 0) throw new DomainException('The points are worth more than the balance.');
        DB::transaction(function () use ($f, $points, $amount) {
            $this->add($f->guest, -$points, "Redeemed on folio {$f->number}");
            app(FolioService::class)->charge($f, 'accommodation', "Loyalty discount ($points points)", Money::neg($amount), inclusive: true);
        });
    }
}
