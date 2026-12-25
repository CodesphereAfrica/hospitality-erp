<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\Folio;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Services\Payments\GatewayFactory;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(private FxService $fx, private LedgerService $ledger, private FolioService $folios, private GatewayFactory $gateways, private AutomationService $automation) {}

    /** The account money lands in: the chosen one, or the first active match for method and currency. */
    public function accountFor(string $method, string $currency, ?int $id = null): BankAccount
    {
        if ($id) {
            $a = BankAccount::where('is_active', true)->findOrFail($id);
            if ($a->currency !== $currency) throw new DomainException("{$a->name} holds {$a->currency}, not $currency.");
            return $a;
        }
        $kind = ['cash' => 'cash', 'mobile' => 'mobile'][$method] ?? 'bank';
        return BankAccount::where(['kind' => $kind, 'currency' => $currency, 'is_active' => true])->orderBy('id')->first()
            ?? throw new DomainException("No active $kind account in $currency. Add one under Cash and bank accounts.");
    }

    public function receive(Folio $folio, string $method, string $currency, mixed $amount, array $o = []): Payment
    {
        $amount = Money::round($amount, $currency);
        if (Money::cmp($amount, 0) <= 0) throw new DomainException('Enter an amount above zero.');
        if (! in_array($currency, Tenancy::current()->tenant()->currencies(), true)) throw new DomainException("$currency is not an accepted currency.");
        $payment = DB::transaction(function () use ($folio, $method, $currency, $amount, $o) {
            $folio = Folio::lockForUpdate()->findOrFail($folio->id);
            if (! empty($o['idempotency_key']) && ($old = Payment::where('idempotency_key', $o['idempotency_key'])->first())) return $old;
            if ($folio->status === 'closed') throw new DomainException('This folio is closed.');
            $date = $folio->property->today()->toDateString();
            [$base, $rate] = $this->fx->toBase($amount, $currency, $date);
            $inFolio = $this->fx->convert($amount, $currency, $folio->currency, $date);
            // Paying the exact converted balance must clear it, not leave a rounding crumb behind.
            $balance = $folio->balance();
            if ($currency !== $folio->currency && Money::cmp($this->fx->convert($balance, $folio->currency, $currency, $date), $amount) === 0) $inFolio = $balance;
            $early = in_array($folio->reservation->status, ['hold', 'tentative', 'confirmed', 'waitlist']);
            $acct = $this->accountFor($method, $currency, $o['bank_account_id'] ?? null);
            $p = Payment::create(['property_id' => $folio->property_id, 'folio_id' => $folio->id, 'number' => Sequence::next('payment', Sequence::prefix('receipt', 'RC')), 'kind' => $early ? 'deposit' : 'payment', 'method' => $method, 'provider' => $o['provider'] ?? null,
                'currency' => $currency, 'amount' => $amount, 'base_amount' => $base, 'folio_amount' => $inFolio, 'rate_to_base' => $rate, 'rate_source' => $currency === Tenancy::current()->tenant()->currency ? null : 'exchange_rates', 'external_ref' => $o['external_ref'] ?? null,
                'account_id' => $acct->id, 'cashier_shift_id' => $method === 'cash' ? $this->openShift()?->id : null, 'note' => $o['note'] ?? null, 'received_by' => auth('web')->id(), 'received_at' => now(), 'idempotency_key' => $o['idempotency_key'] ?? null]);
            $credit = $early ? 'deposits' : ($folio->status === 'city_ledger' ? 'city_ledger' : 'guest_ledger');
            $this->ledger->post("Receipt {$p->number} on folio {$folio->number}", $date, [
                ['account' => $acct->account_id, 'debit' => $base, 'currency' => $currency, 'currency_amount' => $amount],
                ['account' => $credit, 'credit' => $base, 'currency' => $folio->currency, 'currency_amount' => Money::neg($inFolio)],
            ], ['property_id' => $folio->property_id, 'folio_id' => $folio->id, 'source' => $p, 'dedupe' => "payment:{$p->id}"]);
            if ($folio->status === 'city_ledger' && Money::isZero($folio->balance())) {
                $folio->update(['status' => 'closed']);
                $this->folios->settleExchange($folio);
            }
            return $p;
        }, 3);
        if ($payment->wasRecentlyCreated) {
            $r = $folio->reservation->fresh();
            if (in_array($r->status, ['hold', 'tentative']) && Money::cmp($folio->paid(), $r->deposit_required) >= 0) app(ReservationService::class)->confirm($r);
            $this->automation->fire('payment.received', $r, "payment:{$payment->id}", ['amount' => Money::format($payment->amount, $payment->currency)]);
        }
        return $payment;
    }

    public function openShift(): ?CashierShift
    {
        return auth('web')->check() ? CashierShift::where('user_id', auth('web')->id())->whereNull('closed_at')->first() : null;
    }

    public function requestRefund(Payment $p, mixed $amount, string $reason): RefundRequest
    {
        if ($p->kind === 'refund') throw new DomainException('A refund cannot be refunded.');
        $amount = Money::round($amount, $p->currency);
        return DB::transaction(function () use ($p, $amount, $reason) {
            Payment::lockForUpdate()->findOrFail($p->id);
            $used = Money::sum(RefundRequest::where('payment_id', $p->id)->whereIn('status', ['pending', 'approved'])->get(), 'amount');
            if (Money::cmp($amount, 0) <= 0 || Money::cmp(Money::add($used, $amount), $p->amount) > 0) throw new DomainException('The refund is more than what remains of this payment.');
            return RefundRequest::create(['payment_id' => $p->id, 'amount' => $amount, 'reason' => $reason, 'requested_by' => auth('web')->id()]);
        }, 3);
    }

    /** A second person approves. The original payment's exchange rate is used, never today's. */
    public function decideRefund(RefundRequest $rq, bool $approve): void
    {
        DB::transaction(function () use ($rq, $approve) {
            $rq = RefundRequest::lockForUpdate()->findOrFail($rq->id);
            if ($rq->status !== 'pending') throw new DomainException('This refund was already decided.');
            if ($approve && (int) $rq->requested_by === (int) auth('web')->id() && ! Tenancy::current()->tenant()->setting('allow_self_approval', false)) throw new DomainException('Someone other than the requester must approve a refund.');
            if (! $approve) { $rq->update(['status' => 'rejected', 'decided_by' => auth('web')->id()]); return; }
            $p = $rq->payment;
            $full = Money::cmp($rq->amount, $p->amount) === 0;
            $baseCur = Tenancy::current()->tenant()->currency;
            $base = $full ? $p->base_amount : Money::round(Money::mul($rq->amount, $p->rate_to_base), $baseCur);
            $folio = $p->folio;
            $inFolio = $folio ? ($full ? $p->folio_amount : Money::round(Money::mul($p->folio_amount, Money::div($rq->amount, $p->amount, 12)), $folio->currency)) : 0;
            $acct = BankAccount::findOrFail($p->account_id);
            $out = Payment::create(['property_id' => $p->property_id, 'folio_id' => $p->folio_id, 'refund_of_id' => $p->id, 'number' => Sequence::next('payment', Sequence::prefix('receipt', 'RC')), 'kind' => 'refund', 'method' => $p->method, 'provider' => $p->provider, 'currency' => $p->currency, 'amount' => $rq->amount,
                'base_amount' => $base, 'folio_amount' => $inFolio, 'rate_to_base' => $p->rate_to_base, 'rate_source' => 'original payment', 'account_id' => $acct->id, 'cashier_shift_id' => $p->method === 'cash' ? $this->openShift()?->id : null, 'note' => $rq->reason, 'received_by' => auth('web')->id(), 'received_at' => now(), 'idempotency_key' => "refund:{$rq->id}"]);
            $held = $folio ? Money::neg($this->ledger->folioBalance($folio->id, 'deposits')) : '0';
            $debit = Money::cmp($held, $base) >= 0 ? 'deposits' : ($folio?->status === 'city_ledger' ? 'city_ledger' : 'guest_ledger');
            $this->ledger->post("Refund {$out->number} of {$p->number}", ($p->property ?? $folio?->property)?->today()->toDateString() ?? now()->toDateString(), [
                ['account' => $debit, 'debit' => $base, 'currency' => $folio->currency ?? $p->currency, 'currency_amount' => $inFolio ?: $rq->amount],
                ['account' => $acct->account_id, 'credit' => $base, 'currency' => $p->currency, 'currency_amount' => Money::neg($rq->amount)],
            ], ['property_id' => $p->property_id, 'folio_id' => $p->folio_id, 'source' => $out, 'dedupe' => "payment:{$out->id}"]);
            $rq->update(['status' => 'approved', 'decided_by' => auth('web')->id(), 'refund_payment_id' => $out->id]);
        }, 3);
        $rq->refresh();
    }

    // ---- Online payments ---------------------------------------------------------------------

    public function startOnline(Folio $folio, string $provider, mixed $amount, string $currency, ?string $payer, string $returnUrl): PaymentIntent
    {
        $amount = Money::round($amount, $currency);
        if (Money::cmp($amount, 0) <= 0) throw new DomainException('Nothing to pay.');
        $gateway = $this->gateways->forTenant($provider);
        $i = PaymentIntent::create(['folio_id' => $folio->id, 'reservation_id' => $folio->reservation_id, 'provider' => $provider, 'reference' => (string) Str::uuid(), 'currency' => $currency, 'amount' => $amount, 'payer' => $payer]);
        $res = $gateway->start($i->reference, $amount, $currency, ['payer' => $payer, 'email' => $folio->guest->email, 'name' => $folio->guest->name, 'description' => $folio->reservation->reference, 'return_url' => str_replace('INTENT', $i->reference, $returnUrl)]);
        $i->update(['provider_ref' => $res['provider_ref'] ?? null, 'checkout_url' => $res['url'] ?? null, 'status' => $res['ok'] ? 'pending' : 'failed', 'error' => $res['error'] ?? null]);
        return $i;
    }

    /** Ask the provider's server what happened. Redirects and callbacks are only a hint to look. */
    public function verifyIntent(PaymentIntent $i): PaymentIntent
    {
        if ($i->status === 'succeeded') return $i;
        $res = $this->gateways->forTenant($i->provider)->verify($i->reference, $i->provider_ref, $i->currency);
        if ($res['status'] === 'pending') return $i;
        if ($res['status'] === 'failed') { $i->update(['status' => 'failed', 'error' => $res['error'] ?? 'Declined']); return $i; }
        if (isset($res['amount']) && (Money::cmp($res['amount'], $i->amount) !== 0 || strtoupper($res['currency']) !== $i->currency)) {
            $i->update(['status' => 'review', 'error' => 'Provider reported '.$res['currency'].' '.\App\Support\Numbers::show($res['amount']).', expected '.Money::format($i->amount, $i->currency)]);
            return $i;
        }
        DB::transaction(function () use ($i, $res) {
            $l = PaymentIntent::lockForUpdate()->findOrFail($i->id);
            if ($l->status === 'succeeded') return;
            $r = Reservation::findOrFail($l->reservation_id);
            if (in_array($r->status, ['expired', 'cancelled'])) {
                // Money arrived after the hold lapsed: keep it as a deposit; re-confirm only if a room is still free.
                try { if ($r->status === 'expired') app(ReservationService::class)->confirm($r); } catch (DomainException $e) { $l->error = 'Paid after the hold expired and the room is gone. Rebook or refund.'; }
            }
            $method = in_array($l->provider, ['mtn_momo', 'airtel_money']) ? 'mobile' : 'card';
            $p = $this->receive($l->folio, $method, $l->currency, $l->amount, ['provider' => $l->provider, 'external_ref' => $res['provider_ref'] ?? $l->provider_ref, 'idempotency_key' => "intent:{$l->reference}"]);
            $l->fill(['status' => 'succeeded', 'payment_id' => $p->id])->save();
        }, 3);
        return $i->refresh();
    }
}
