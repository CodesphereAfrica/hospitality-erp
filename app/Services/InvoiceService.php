<?php

namespace App\Services;

use App\Jobs\SubmitFiscalDocument;
use App\Models\FiscalDocument;
use App\Models\Folio;
use App\Models\Invoice;
use App\Models\PosOrder;
use App\Services\Fiscal\FiscalAdapters;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    public function __construct(private FxService $fx, private FolioService $folios, private TaxService $tax, private FiscalAdapters $fiscal) {}

    public function issue(Folio $folio, bool $onlyIfCharges = false): ?Invoice
    {
        return DB::transaction(function () use ($folio, $onlyIfCharges) {
            $folio = Folio::lockForUpdate()->findOrFail($folio->id);
            $lines = $folio->lines()->whereNull('invoice_id')->orderBy('service_date')->orderBy('id')->get();
            // A charge and its reversal that were both never invoiced cancel out and are left off.
            $rev = $lines->pluck('reverses_id')->filter();
            $skip = $lines->whereIn('id', $rev)->pluck('id')->merge($lines->whereIn('reverses_id', $lines->pluck('id'))->pluck('id'));
            $use = $lines->whereNotIn('id', $skip);
            if ($use->isEmpty()) {
                if ($onlyIfCharges) return null;
                throw new DomainException('There are no new charges to invoice.');
            }
            $c = $folio->company;
            $inv = $this->store('invoice', $folio->property_id, $folio->currency, [
                'folio_id' => $folio->id, 'customer_name' => $c->name ?? $folio->guest->name, 'customer_tax_id' => $c->tax_id ?? null, 'customer_address' => $c->address ?? null,
            ], $use->map(fn ($l) => ['description' => $l->description, 'kind' => $l->kind, 'date' => $l->service_date->toDateString(), 'quantity' => (string) (float) $l->quantity, 'net' => $l->net, 'tax' => $l->tax, 'gross' => $l->gross, 'taxes' => $l->taxes])->values()->all());
            $folio->lines()->whereIn('id', $use->pluck('id'))->update(['invoice_id' => $inv->id]);
            return $inv;
        }, 3);
    }

    /** Estimate of the whole booking. Never a tax document. */
    public function proforma(Folio $folio): Invoice
    {
        $r = $folio->reservation;
        $lines = [];
        foreach ($r->rooms as $rr) foreach ($rr->nightly as $n => $rate) {
            $s = $this->tax->split($rate, $r->currency, 'accommodation', $n);
            $lines[] = ['description' => "{$rr->roomType->name}, night of $n", 'kind' => 'accommodation', 'date' => $n, 'quantity' => '1'] + $s;
        }
        if (! $lines) throw new DomainException('Nothing to quote.');
        return DB::transaction(fn () => $this->store('proforma', $folio->property_id, $r->currency, ['folio_id' => $folio->id, 'customer_name' => $folio->company->name ?? $folio->guest->name, 'customer_tax_id' => $folio->company->tax_id ?? null], $lines), 3);
    }

    public function forOrder(PosOrder $o): Invoice
    {
        return $this->store('invoice', $o->property_id, $o->currency, ['customer_name' => 'Walk-in customer'], [['description' => "Order {$o->number}: ".$o->items->map(fn ($i) => "{$i->quantity} x {$i->name}")->implode(', '), 'kind' => 'fnb', 'date' => now()->toDateString(), 'quantity' => '1', 'net' => $o->net, 'tax' => $o->tax, 'gross' => Money::add($o->net, $o->tax), 'taxes' => $o->taxes]]);
    }

    /** Full credit note: reverses every invoiced charge and reopens the folio for correction or refund. */
    public function credit(Invoice $inv, string $reason): Invoice
    {
        if ($inv->type !== 'invoice' || ! $inv->folio_id) throw new DomainException('Only a folio invoice can be credited here.');
        return DB::transaction(function () use ($inv, $reason) {
            $inv = Invoice::lockForUpdate()->findOrFail($inv->id);
            if ($inv->creditNotes()->exists()) throw new DomainException('This invoice was already credited.');
            if ($inv->fiscal_status === 'pending') throw new DomainException('Wait for the fiscal authority to accept the invoice before crediting it.');
            $cn = $this->store('credit_note', $inv->property_id, $inv->currency, ['folio_id' => $inv->folio_id, 'original_invoice_id' => $inv->id, 'customer_name' => $inv->customer_name, 'customer_tax_id' => $inv->customer_tax_id, 'customer_address' => $inv->customer_address, 'reason' => $reason],
                array_map(fn ($l) => array_merge($l, ['net' => Money::neg($l['net']), 'tax' => Money::neg($l['tax']), 'gross' => Money::neg($l['gross']), 'taxes' => TaxService::negate($l['taxes'] ?? [])]), $inv->lines), $inv->rate_to_base);
            $f = Folio::lockForUpdate()->findOrFail($inv->folio_id);
            $wasCity = $f->status === 'city_ledger';
            $f->update(['status' => 'open']);
            if ($wasCity && ! Money::isZero($ar = app(LedgerService::class)->folioBalance($f->id, 'city_ledger'))) {
                app(LedgerService::class)->post("Folio {$f->number} reopened", $f->property->today()->toDateString(), [['account' => 'guest_ledger', 'debit' => $ar], ['account' => 'city_ledger', 'credit' => $ar]], ['property_id' => $f->property_id, 'folio_id' => $f->id, 'source' => $f]);
            }
            foreach ($f->lines()->where('invoice_id', $inv->id)->whereNull('reverses_id')->get() as $l) {
                if (\App\Models\FolioLine::where('reverses_id', $l->id)->exists()) continue;
                $this->folios->reverseLine($l, "credit note {$cn->number}")->update(['invoice_id' => $cn->id]);
            }
            return $cn;
        }, 3);
    }

    private function store(string $type, int $propertyId, string $currency, array $a, array $lines, ?string $rate = null): Invoice
    {
        $tenant = Tenancy::current()->tenant();
        $rate ??= $this->fx->rate($currency, $tenant->currency);
        $total = Money::round(Money::sum($lines, 'gross'), $currency);
        $adapter = $type === 'proforma' ? null : $this->fiscal->active();
        $inv = Invoice::create($a + ['property_id' => $propertyId, 'type' => $type, 'number' => Sequence::next($type, Sequence::prefix($type, ['invoice' => 'INV-', 'proforma' => 'PF-', 'credit_note' => 'CN-'][$type])), 'currency' => $currency, 'rate_to_base' => $rate,
            'net' => Money::round(Money::sum($lines, 'net'), $currency), 'tax' => Money::round(Money::sum($lines, 'tax'), $currency), 'total' => $total, 'base_total' => $this->fx->convert($total, $currency, $tenant->currency, rate: $rate),
            'lines' => $lines, 'taxes' => TaxService::merge(array_column($lines, 'taxes')), 'fiscal_status' => $adapter ? 'pending' : ($type !== 'proforma' && $this->fiscal->required() ? 'not_configured' : 'not_required'), 'issued_at' => now(), 'issued_by' => auth('web')->id()]);
        if ($adapter) {
            $seq = (int) Sequence::next('fiscal:'.$adapter->key(), '', 1);
            $doc = FiscalDocument::create(['invoice_id' => $inv->id, 'adapter' => $adapter->key(), 'sequence' => $seq]);
            SubmitFiscalDocument::dispatch($inv->tenant_id, $doc->id)->afterCommit();
        }
        return $inv;
    }
}
