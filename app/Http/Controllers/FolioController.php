<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Folio;
use App\Models\FolioLine;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\RefundRequest;
use App\Services\DomainException;
use App\Services\ExportService;
use App\Services\FolioService;
use App\Services\InvoiceService;
use App\Services\LoyaltyService;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Http\Request;

class FolioController extends Controller
{
    public function charge(Request $r, Folio $folio, FolioService $svc)
    {
        $d = $r->validate(['kind' => 'required|in:laundry,service,fee,fnb,accommodation', 'description' => 'required|string|max:200', 'quantity' => 'required|numeric|min:0.01|max:10000', 'amount' => ['required', 'money', 'numeric', 'decimal:0,4']]);
        if (Money::isZero($d['amount'])) throw new \App\Services\DomainException('Enter a price. It cannot be zero.');
        if (Money::cmp($d['amount'], 0) < 0) abort_unless($r->user()->allowed('invoices.reverse'), 403, 'Only a manager can give a discount.');
        $svc->charge($folio, $d['kind'], $d['description'], $d['amount'], $d['quantity']);
        return $this->ok('Charge added.');
    }

    public function reverse(Request $r, FolioLine $line, FolioService $svc)
    {
        abort_unless(Folio::whereKey($line->folio_id)->exists(), 404);
        if ($line->invoice_id) throw new DomainException('This charge is on an invoice. Issue a credit note instead.');
        $svc->reverseLine($line, $r->validate(['reason' => 'required|string|max:120'])['reason']);
        return $this->ok('Charge reversed.');
    }

    public function pay(Request $r, Folio $folio, PaymentService $svc)
    {
        $d = $r->validate(['method' => 'required|in:cash,card,bank,mobile', 'currency' => $this->currencyRule(), 'amount' => self::MONEY, 'bank_account_id' => $this->mine(BankAccount::class, true), 'external_ref' => 'nullable|string|max:100', 'idempotency_key' => 'required|string|max:100']);
        $p = $svc->receive($folio, $d['method'], $d['currency'], $d['amount'], $d);
        return $this->ok('Payment '.$p->number.' recorded: '.Money::format($p->amount, $p->currency).'.');
    }

    /** Ask a guest to pay by phone prompt or link. */
    public function request(Request $r, Folio $folio, PaymentService $svc)
    {
        $d = $r->validate(['provider' => 'required|string|max:30', 'currency' => $this->currencyRule(), 'amount' => self::MONEY, 'payer' => 'nullable|string|max:30']);
        $i = $svc->startOnline($folio, $d['provider'], $d['amount'], $d['currency'], $d['payer'] ?? null, route('pay.return', 'INTENT'));
        if ($i->status === 'failed') throw new DomainException($i->error ?? 'The provider refused the request.');
        return back()->with('ok', $i->checkout_url ? 'Payment link ready. Send it to the guest.' : 'Request sent to the guest\'s phone.')->with('link', $i->checkout_url);
    }

    public function check(PaymentIntent $intent, PaymentService $svc) { $svc->verifyIntent($intent); return $this->ok('Payment status: '.$intent->status.'.'); }

    public function redeem(Request $r, Folio $folio, LoyaltyService $svc) { $svc->redeem($folio, (int) $r->validate(['points' => 'required|integer|min:1'])['points']); return $this->ok('Points redeemed.'); }

    public function close(Request $r, Folio $folio, FolioService $svc) { $svc->close($folio, $r->boolean('bill_company')); return $this->ok('Folio closed.'); }

    public function invoice(Request $r, Folio $folio, InvoiceService $svc)
    {
        $i = $r->input('type') === 'proforma' ? $svc->proforma($folio) : $svc->issue($folio);
        return $this->ok("{$i->number} issued.");
    }

    public function credit(Request $r, Invoice $invoice, InvoiceService $svc)
    {
        $cn = $svc->credit($invoice, $r->validate(['reason' => 'required|string|max:200'])['reason']);
        return $this->ok("Credit note {$cn->number} issued. The folio is open again.");
    }

    public function invoices(Request $r)
    {
        return view('app.finance.invoices', ['rows' => Invoice::with('folio.reservation')->when($r->type, fn ($q, $v) => $q->where('type', $v))->when($r->fiscal, fn ($q, $v) => $q->where('fiscal_status', $v))->when($r->q, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', 'like', "%$v%")->orWhere('customer_name', 'like', "%$v%")))->latest('id')->paginate(25)->withQueryString(), 'docs' => \App\Models\FiscalDocument::latest('id')->limit(500)->get()->keyBy('invoice_id')]);
    }

    public function pdf(Invoice $invoice)
    {
        $invoice->load('property', 'original', 'folio.reservation');
        $doc = \App\Models\FiscalDocument::where('invoice_id', $invoice->id)->first();
        return response(ExportService::pdf('pdf.invoice', ['i' => $invoice, 'doc' => $doc]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9_-]/', '-', $invoice->number).'.pdf"']);
    }

    public function receipt(Payment $payment)
    {
        return response(ExportService::pdf('pdf.receipt', ['p' => $payment->load('folio.guest', 'property')]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9_-]/', '-', $payment->number).'.pdf"']);
    }

    public function retryFiscal(Invoice $invoice)
    {
        $d = \App\Models\FiscalDocument::where('invoice_id', $invoice->id)->firstOrFail();
        \App\Jobs\SubmitFiscalDocument::dispatch($invoice->tenant_id, $d->id);
        return $this->ok('Submission queued.');
    }

    public function payments(Request $r)
    {
        return view('app.finance.payments', ['rows' => Payment::with('folio.guest', 'folio.reservation')->when($r->method, fn ($q, $v) => $q->where('method', $v))->when($r->q, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', 'like', "%$v%")->orWhere('external_ref', 'like', "%$v%")))->latest('id')->paginate(25)->withQueryString(),
            'refunds' => RefundRequest::with('payment.folio.guest')->whereHas('payment')->where('status', 'pending')->get(), 'intents' => PaymentIntent::with('reservation')->whereIn('status', ['pending', 'review', 'failed'])->latest()->limit(20)->get(), 'users' => \App\Models\User::whereIn('id', RefundRequest::pluck('requested_by'))->pluck('name', 'id')]);
    }

    public function refund(Request $r, Payment $payment, PaymentService $svc)
    {
        $d = $r->validate(['amount' => self::MONEY, 'reason' => 'required|string|max:200']);
        $svc->requestRefund($payment, $d['amount'], $d['reason']);
        return $this->ok('Refund requested. A manager must approve it.');
    }

    public function decideRefund(Request $r, RefundRequest $refund, PaymentService $svc)
    {
        abort_unless(Payment::whereKey($refund->payment_id)->exists(), 404);
        $svc->decideRefund($refund, $r->input('decision') === 'approve');
        return $this->ok($refund->status === 'approved' ? 'Refund approved and recorded. Send the money through the original channel.' : 'Refund rejected.');
    }
}
