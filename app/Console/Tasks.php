<?php

namespace App\Console;

use App\Jobs\SubmitFiscalDocument;
use App\Models\Asset;
use App\Models\FiscalDocument;
use App\Models\Guest;
use App\Models\LoyaltyTransaction;
use App\Models\MaintenanceRequest;
use App\Models\MessageLog;
use App\Models\PaymentIntent;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Stay;
use App\Models\Tenant;
use App\Services\AutomationService;
use App\Services\ExpenseService;
use App\Services\HousekeepingService;
use App\Services\LoyaltyService;
use App\Services\PaymentService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Support\Tenancy;

class Tasks
{
    /** One tenant's failure is reported and never stops the others. */
    private function each(callable $fn): void
    {
        foreach (Tenant::with('subscription.plan')->where('is_blocked', false)->get() as $t) {
            Tenancy::current()->run($t, fn () => $fn($t));
        }
    }

    private function safely(callable $fn): void { try { $fn(); } catch (\Throwable $e) { report($e); } }

    public function everyMinute(): void
    {
        \Illuminate\Support\Facades\Cache::put('scheduler_beat', now()->toDateTimeString(), 3600);
        $this->each(function (Tenant $t) {
            foreach (Reservation::whereIn('status', ['hold', 'tentative'])->whereNotNull('hold_expires_at')->where('hold_expires_at', '<=', now())->get() as $r) $this->safely(function () use ($r) {
                // A payment may be in flight: ask the provider once more before letting the room go.
                foreach (PaymentIntent::where(['reservation_id' => $r->id, 'status' => 'pending'])->get() as $i) $this->safely(fn () => app(PaymentService::class)->verifyIntent($i));
                if (! in_array($r->refresh()->status, ['hold', 'tentative'])) return;
                app(ReservationService::class)->cancel($r, 'Not paid in time', 'expired');
                app(AutomationService::class)->fire('booking.abandoned', $r);
            });
            foreach (PaymentIntent::where('status', 'pending')->whereBetween('created_at', [now()->subDay(), now()->subSeconds(20)])->get() as $i) $this->safely(fn () => app(PaymentService::class)->verifyIntent($i));
            foreach (FiscalDocument::whereIn('status', ['pending', 'failed', 'sending'])->where('updated_at', '<', now()->subMinutes(2))->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('sequence')->limit(50)->get() as $d) SubmitFiscalDocument::dispatch($t->id, $d->id);
            MessageLog::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(15))->update(['status' => 'failed', 'error' => 'Interrupted while sending; delivery unknown']);
            $this->safely(fn () => app(AutomationService::class)->sendDue());
        });
    }

    public function hourly(): void
    {
        $this->each(function (Tenant $t) {
            foreach (Property::where('is_active', true)->get() as $p) $this->safely(fn () => $this->property($p));
            $this->safely(fn () => app(HousekeepingService::class)->extendOverdue());
            $this->safely(fn () => $this->expirePoints());
            $prev = now()->subMonthNoOverflow()->format('Y-m');
            if (now()->day <= 3) $this->safely(fn () => app(ExpenseService::class)->depreciate($prev));
            foreach (Asset::where('is_active', true)->whereNotNull('next_service_on')->where('next_service_on', '<=', now()->toDateString())->get() as $a) $this->safely(function () use ($a) {
                if (MaintenanceRequest::where(['asset_id' => $a->id, 'kind' => 'preventive'])->where('status', '!=', 'approved')->exists()) return;
                app(HousekeepingService::class)->report(['property_id' => $a->property_id, 'asset_id' => $a->id, 'title' => "Scheduled service: {$a->name}", 'kind' => 'preventive', 'severity' => 'normal']);
            });
        });
    }

    /** Night audit: everything here is keyed, so running it every hour changes nothing twice. */
    private function property(Property $p): void
    {
        $today = $p->today()->toDateString();
        foreach (Stay::with('reservationRoom', 'folio', 'room')->where(['property_id' => $p->id, 'status' => 'active'])->get() as $s) {
            $this->safely(fn () => app(StayService::class)->postNights($s, $today));
            if ($s->reservationRoom->departure->toDateString() === $today && (int) now($p->timezone)->format('G') >= 7) app(AutomationService::class)->fire('stay.checkout_due', $s->reservation, "due:{$s->id}:$today");
        }
        $tomorrow = $p->today()->addDay()->toDateString();
        foreach (Reservation::where(['property_id' => $p->id, 'status' => 'confirmed', 'arrival' => $tomorrow])->get() as $r) app(AutomationService::class)->fire('reservation.pre_arrival', $r, "pre:{$r->id}:$tomorrow");
        if (Tenancy::current()->tenant()->setting('auto_no_show', false)) {
            foreach (Reservation::where(['property_id' => $p->id, 'status' => 'confirmed'])->where('arrival', '<', $today)->get() as $r) $this->safely(fn () => app(ReservationService::class)->cancel($r, 'Did not arrive', 'no_show'));
        }
    }

    private function expirePoints(): void
    {
        foreach (LoyaltyTransaction::where('points', '>', 0)->where('expires_on', '<', now()->toDateString())->get()->groupBy('guest_id') as $gid => $rows) {
            $g = Guest::find($gid);
            foreach ($rows as $x) {
                if (LoyaltyTransaction::where('dedupe_key', "expire:{$x->id}")->exists()) continue;
                // Points already spent are not taken twice.
                $lapsed = LoyaltyTransaction::where('guest_id', $gid)->where('points', '>', 0)->where('expires_on', '<', now()->toDateString())->where('id', '<=', $x->id)->sum('points');
                $spent = -LoyaltyTransaction::where('guest_id', $gid)->where('points', '<', 0)->sum('points');
                $take = min($g->loyalty_points, max(0, $lapsed - $spent), $x->points);
                if ($take > 0) app(LoyaltyService::class)->add($g, -$take, 'Points expired', "expire:{$x->id}");
            }
        }
    }
}
