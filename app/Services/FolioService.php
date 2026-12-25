<?php

namespace App\Services;

use App\Models\Folio;
use App\Models\FolioLine;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

class FolioService
{
    public function __construct(private TaxService $tax, private FxService $fx, private LedgerService $ledger) {}

    public function charge(Folio $folio, string $kind, string $description, mixed $amount, mixed $qty = 1, ?string $date = null, ?string $dedupe = null, ?bool $inclusive = null, ?string $department = null): FolioLine
    {
        return DB::transaction(function () use ($folio, $kind, $description, $amount, $qty, $date, $dedupe, $inclusive, $department) {
            $folio = Folio::lockForUpdate()->findOrFail($folio->id);
            if ($dedupe && ($old = FolioLine::where('dedupe_key', $dedupe)->first())) return $old;
            if ($folio->status !== 'open') throw new DomainException("Folio {$folio->number} is closed.");
            $date ??= $folio->property->today()->toDateString();
            $s = $this->tax->split(Money::mul($amount, $qty), $folio->currency, $kind, $date, $inclusive);
            $line = $folio->lines()->create(['kind' => $kind, 'description' => $description, 'quantity' => $qty, 'net' => $s['net'], 'tax' => $s['tax'], 'gross' => $s['gross'], 'taxes' => $s['taxes'], 'service_date' => $date, 'dedupe_key' => $dedupe, 'created_by' => auth('web')->id()]);
            $this->postLine($folio, $line, $department);
            return $line;
        }, 3);
    }

    /** Cancels a charge with an equal, opposite line. The original stays visible. */
    public function reverseLine(FolioLine $line, string $reason): FolioLine
    {
        return DB::transaction(function () use ($line, $reason) {
            $folio = Folio::lockForUpdate()->findOrFail($line->folio_id);
            if ($folio->status !== 'open') throw new DomainException('Reopen the folio with a credit note first.');
            if ($line->reverses_id || FolioLine::where('reverses_id', $line->id)->exists()) throw new DomainException('This charge was already reversed.');
            $n = $folio->lines()->create(['kind' => $line->kind, 'description' => "Reversal: {$line->description} ($reason)", 'quantity' => $line->quantity, 'net' => Money::neg($line->net), 'tax' => Money::neg($line->tax), 'gross' => Money::neg($line->gross),
                'taxes' => TaxService::negate($line->taxes ?? []), 'service_date' => $folio->property->today()->toDateString(), 'reverses_id' => $line->id, 'created_by' => auth('web')->id()]);
            $this->postLine($folio, $n, null, $line->service_date->toDateString());
            return $n;
        }, 3);
    }

    private function postLine(Folio $folio, FolioLine $line, ?string $department = null, ?string $rateDate = null): void
    {
        if (Money::isZero($line->gross)) return;
        $rate = $this->fx->rate($folio->currency, $base = Tenancy::current()->tenant()->currency, $rateDate ?? $line->service_date->toDateString());
        $b = fn ($v) => $this->fx->convert($v, $folio->currency, $base, rate: $rate);
        $rows = [['account' => 'rev_'.(in_array($line->kind, ['accommodation', 'fnb', 'laundry', 'fee']) ? $line->kind : 'service'), 'credit' => $b($line->net), 'currency' => $folio->currency, 'currency_amount' => Money::neg($line->net), 'department' => $department ?? $line->kind]];
        foreach ($line->taxes ?? [] as $t) $rows[] = ['account' => 'tax_payable', 'credit' => $b($t['amount']), 'currency' => $folio->currency, 'currency_amount' => Money::neg($t['amount']), 'memo' => $t['code']];
        array_unshift($rows, ['account' => 'guest_ledger', 'debit' => Money::sum($rows, 'credit'), 'currency' => $folio->currency, 'currency_amount' => $line->gross]);
        $this->ledger->post("Folio {$folio->number}: {$line->description}", $line->service_date->toDateString(), $rows, ['property_id' => $folio->property_id, 'folio_id' => $folio->id, 'source' => $line, 'dedupe' => "folio-line:{$line->id}"]);
    }

    /** At arrival (or when a fee is kept) deposits stop being a liability and settle the guest ledger. */
    public function applyDeposits(Folio $folio): void
    {
        $held = Money::neg($this->ledger->folioBalance($folio->id, 'deposits'));
        if (Money::cmp($held, 0) <= 0) return;
        $this->ledger->post("Deposits applied to folio {$folio->number}", $folio->property->today()->toDateString(), [['account' => 'deposits', 'debit' => $held], ['account' => 'guest_ledger', 'credit' => $held]], ['property_id' => $folio->property_id, 'folio_id' => $folio->id, 'source' => $folio]);
    }

    /** Close a settled folio, or move what a company owes to the city ledger within its credit limit. */
    public function close(Folio $folio, bool $toCompany = false): void
    {
        DB::transaction(function () use ($folio, $toCompany) {
            $f = Folio::lockForUpdate()->findOrFail($folio->id);
            if ($f->status !== 'open') return;
            $bal = $f->balance();
            if (Money::isZero($bal)) {
                $f->update(['status' => 'closed']);
                $this->settleExchange($f);
                return;
            }
            if (Money::cmp($bal, 0) < 0) throw new DomainException('The guest is owed '.Money::format(Money::neg($bal), $f->currency).'. Refund it before closing.');
            if (! $toCompany || ! $f->company) throw new DomainException('Outstanding balance: '.Money::format($bal, $f->currency).'.');
            [$owedNow] = $this->fx->toBase($bal, $f->currency);
            $owed = $owedNow;
            foreach (Folio::where('company_id', $f->company_id)->where('status', 'city_ledger')->get() as $o) $owed = Money::add($owed, $this->fx->toBase($o->balance(), $o->currency)[0]);
            if (Money::cmp($owed, $f->company->credit_limit) > 0) throw new DomainException("{$f->company->name} would exceed its credit limit.");
            $ar = $this->ledger->folioBalance($f->id, 'guest_ledger');
            if (! Money::isZero($ar)) $this->ledger->post("Folio {$f->number} to {$f->company->name}", $f->property->today()->toDateString(), [['account' => 'city_ledger', 'debit' => $ar], ['account' => 'guest_ledger', 'credit' => $ar]], ['property_id' => $f->property_id, 'folio_id' => $f->id, 'source' => $f]);
            $f->update(['status' => 'city_ledger']);
        }, 3);
        $folio->refresh();
    }

    /** Once nothing is owed in the folio currency, any base-currency remainder is an exchange difference. */
    public function settleExchange(Folio $f): void
    {
        foreach (['guest_ledger', 'city_ledger'] as $key) {
            $left = $this->ledger->folioBalance($f->id, $key);
            if (Money::isZero($left)) continue;
            $loss = Money::cmp($left, 0) > 0;
            $abs = $loss ? $left : Money::neg($left);
            $this->ledger->post("Exchange difference on folio {$f->number}", $f->property->today()->toDateString(), $loss
                ? [['account' => 'fx_loss', 'debit' => $abs], ['account' => $key, 'credit' => $abs]]
                : [['account' => $key, 'debit' => $abs], ['account' => 'fx_gain', 'credit' => $abs]], ['property_id' => $f->property_id, 'folio_id' => $f->id, 'source' => $f]);
        }
    }
}
