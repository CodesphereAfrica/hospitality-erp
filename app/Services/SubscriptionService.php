<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\SaasPromo;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Services\Payments\GatewayFactory;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** What hotels pay CodeSphere Africa. Has its own invoices, payments and provider accounts; never touches guest money. */
class SubscriptionService
{
    public function current(): ?Subscription { return Tenancy::current()->tenant()->subscription; }
    public function has(string $feature): bool { return $this->current()?->hasFeature($feature) ?? false; }

    public function usage(string $k): int
    {
        return match ($k) {
            'properties' => Property::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->count(),
            'rooms' => Room::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->where('is_active', true)->count(),
            'users' => Membership::where('is_active', true)->count(),
            'employees' => Employee::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->where('status', 'active')->count(),
            'reservations_month' => Reservation::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->where('created_at', '>=', now()->startOfMonth())->whereNotIn('status', ['expired'])->count(),
            'messages_month' => MessageLog::where('status', 'sent')->where('sent_at', '>=', now()->startOfMonth())->count(),
            'storage_mb' => (int) ceil(TenantFiles::bytes() / 1048576),
            default => 0,
        };
    }

    public function assertLimit(string $k, int $adding = 1): void
    {
        $l = $this->current()?->limit($k);
        if ($l !== null && $this->usage($k) + $adding > $l) throw new DomainException('Your plan allows '.$l.' '.strtolower(Plan::LIMITS[$k]).'. Upgrade under Subscription to add more.');
    }

    public function start(Tenant $t, Plan $plan, string $interval, ?string $promo = null): Subscription
    {
        $cur = $plan->price($t->currency, $interval) !== null ? $t->currency : 'USD';
        if ($plan->price($cur, $interval) === null) throw new DomainException('This plan has no price for that billing period.');
        return Subscription::create(['tenant_id' => $t->id, 'plan_id' => $plan->id, 'status' => $plan->trial_days ? 'trial' : 'pending', 'interval' => $interval, 'currency' => $cur, 'trial_ends_at' => $plan->trial_days ? now()->addDays($plan->trial_days) : null, 'promo_id' => SaasPromo::usable($promo)?->id]);
    }

    /** The open invoice for the next period, created once. */
    public function invoice(Subscription $s, ?Plan $plan = null, ?string $interval = null): SubscriptionInvoice
    {
        return DB::transaction(function () use ($s, $plan, $interval) {
            $s = Subscription::lockForUpdate()->findOrFail($s->id);
            $plan ??= $s->nextPlan ?? $s->plan;
            $interval ??= $s->interval;
            $price = $plan->price($s->currency, $interval) ?? throw new DomainException('This plan has no price for that billing period.');
            if ($s->promo_id && ($p = SaasPromo::find($s->promo_id)) && ! $s->invoices()->where('status', 'paid')->exists()) $price = Money::sub($price, Money::pct($price, $p->percent));
            $start = $s->period_end && $s->period_end->isFuture() ? $s->period_end : now();
            $open = $s->invoices()->where('status', 'open')->first();
            $data = ['plan_id' => $plan->id, 'interval' => $interval, 'currency' => $s->currency, 'amount' => Money::round($price, $s->currency), 'due_on' => $start->toDateString(), 'period_start' => $start, 'period_end' => $start->copy()->addMonthsNoOverflow(Plan::INTERVALS[$interval])];
            if ($open) { if (! $open->payments()->where('status', 'pending')->exists()) $open->update($data); return $open; }
            $n = DB::table('platform_settings')->where('key', 'saas_invoice_seq')->lockForUpdate()->value('value') ?? 0;
            DB::table('platform_settings')->updateOrInsert(['key' => 'saas_invoice_seq'], ['value' => $n + 1]);
            return $s->invoices()->create($data + ['tenant_id' => $s->tenant_id, 'number' => 'CSA-'.now()->year.'-'.str_pad($n + 1, 5, '0', STR_PAD_LEFT), 'status' => 'open']);
        }, 3);
    }

    public function pay(SubscriptionInvoice $inv, string $provider, ?string $payer, string $returnUrl): array
    {
        if ($inv->status !== 'open') throw new DomainException('This invoice is not open.');
        $ref = (string) Str::uuid();
        $res = app(GatewayFactory::class)->forPlatform($provider)->start($ref, $inv->amount = Money::round($inv->amount, $inv->currency), $inv->currency, ['payer' => $payer, 'email' => $inv->tenant->email, 'name' => $inv->tenant->name, 'description' => $inv->number, 'return_url' => str_replace('INTENT', $ref, $returnUrl)]);
        $p = SubscriptionPayment::create(['tenant_id' => $inv->tenant_id, 'subscription_invoice_id' => $inv->id, 'provider' => $provider, 'reference' => $ref, 'provider_ref' => $res['provider_ref'] ?? null, 'currency' => $inv->currency, 'amount' => $inv->amount, 'status' => $res['ok'] ? 'pending' : 'failed', 'error' => $res['error'] ?? null]);
        return [$p, $res['url'] ?? null];
    }

    public function verify(SubscriptionPayment $p): SubscriptionPayment
    {
        if ($p->status !== 'pending') return $p;
        $r = app(GatewayFactory::class)->forPlatform($p->provider)->verify($p->reference, $p->provider_ref, $p->currency);
        if ($r['status'] === 'pending') return $p;
        $good = $r['status'] === 'succeeded' && (! isset($r['amount']) || (Money::cmp($r['amount'], $p->amount) === 0 && strtoupper($r['currency']) === $p->currency));
        DB::transaction(function () use ($p, $r, $good) {
            $l = SubscriptionPayment::lockForUpdate()->findOrFail($p->id);
            if ($l->status !== 'pending') return;
            $l->update(['status' => $good ? 'succeeded' : 'failed', 'error' => $good ? null : ($r['error'] ?? 'Amount mismatch'), 'provider_ref' => $r['provider_ref'] ?? $l->provider_ref]);
            if ($good) $this->markPaid($l->invoice);
        }, 3);
        if (! $good) $this->mail($p->tenant, 'Your subscription payment did not go through', "Payment for invoice {$p->invoice->number} was not completed. You can try again or use another method under Subscription.");
        return $p->refresh();
    }

    public function markPaid(SubscriptionInvoice $inv): void
    {
        DB::transaction(function () use ($inv) {
            $inv = SubscriptionInvoice::lockForUpdate()->findOrFail($inv->id);
            if ($inv->status === 'paid') return;
            $s = $inv->subscription;
            // Paid late: the new period starts today, not on the day access lapsed.
            $start = $inv->period_start->isPast() && ! ($s->status === 'active' || $s->status === 'past_due') ? now() : $inv->period_start;
            $end = $start->copy()->addMonthsNoOverflow(Plan::INTERVALS[$inv->interval]);
            $inv->update(['status' => 'paid', 'paid_at' => now(), 'period_start' => $start, 'period_end' => $end]);
            if ($s->promo_id && $s->invoices()->where('status', 'paid')->count() === 1) SaasPromo::whereKey($s->promo_id)->increment('uses');
            $s->update(['status' => 'active', 'plan_id' => $inv->plan_id, 'next_plan_id' => null, 'interval' => $inv->interval, 'period_start' => $start, 'period_end' => $end, 'grace_ends_at' => null]);
        }, 3);
        $this->mail($inv->tenant, 'Payment received, thank you', "Invoice {$inv->number} is paid and your subscription is active.");
    }

    /** Hourly lifecycle. Nothing here deletes customer data. */
    public function tick(): void
    {
        foreach (Subscription::with('plan', 'tenant')->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])->get() as $s) {
            try { $this->advance($s); } catch (\Throwable $e) { report($e); }
        }
        foreach (SubscriptionPayment::where('status', 'pending')->where('created_at', '>', now()->subDays(2))->get() as $p) {
            try { $this->verify($p); } catch (\Throwable $e) { report($e); }
        }
    }

    private function advance(Subscription $s): void
    {
        $t = $s->tenant;
        $end = $s->status === 'trial' ? $s->trial_ends_at : $s->period_end;
        if (in_array($s->status, ['trial', 'active']) && $end?->isPast()) {
            if ($s->cancel_at_period_end) { $s->update(['status' => 'cancelled']); $this->mail($t, 'Your subscription has ended', 'Your records remain available to view and export.'); return; }
            $inv = $this->invoice($s);
            $s->update(['status' => 'past_due', 'grace_ends_at' => now()->addDays($s->plan->grace_days)]);
            $inv->update(['attempts' => 1, 'next_attempt_at' => now()->addDays(3)]);
            $this->mail($t, 'Payment due', "Invoice {$inv->number} is due. Please pay by {$s->grace_ends_at->toFormattedDateString()} to keep full access.");
        } elseif (in_array($s->status, ['trial', 'active']) && ! $s->cancel_at_period_end && $end?->lte(now()->addDays(7)) && ! $s->invoices()->where('status', 'open')->exists()) {
            $inv = $this->invoice($s);
            $this->mail($t, 'Your subscription renews soon', "Invoice {$inv->number} is ready to pay. Your current period ends on {$end->toFormattedDateString()}.");
        } elseif ($s->status === 'past_due' && $s->grace_ends_at?->isPast()) {
            $s->update(['status' => 'suspended']);
            $this->mail($t, 'Your account is now read-only', 'Nothing has been deleted. Pay the open invoice to restore full access.');
        } elseif ($s->status === 'past_due' && ($inv = $s->invoices()->where('status', 'open')->where('next_attempt_at', '<=', now())->first())) {
            $inv->update(['attempts' => $inv->attempts + 1, 'next_attempt_at' => now()->addDays(3)]);
            $this->mail($t, 'Reminder: payment due', "Invoice {$inv->number} is still open.");
        } elseif ($s->status === 'suspended' && $s->grace_ends_at?->lt(now()->subDays(60))) {
            $s->update(['status' => 'expired']);
        }
    }

    public function setStatus(Subscription $s, string $status): void
    {
        $s->update(['status' => $status] + ($status === 'active' && (! $s->period_end || $s->period_end->isPast()) ? ['period_start' => now(), 'period_end' => now()->addMonth()] : []));
        Audit::log("subscription.$status", $s);
    }

    private function mail(Tenant $t, string $subject, string $body): void
    {
        if (! $t->email) return;
        try {
            Mail::html(view('mail.platform', compact('subject', 'body'))->render(), fn ($m) => $m->to($t->email)->subject($subject));
        } catch (\Throwable $e) { report($e); }
    }
}
