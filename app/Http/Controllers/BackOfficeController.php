<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PurchaseOrder;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Warehouse;
use App\Services\DomainException;
use App\Services\ExpenseService;
use App\Services\ExportService;
use App\Services\InventoryService;
use App\Services\LedgerService;
use App\Services\PayrollService;
use App\Services\TaxService;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Http\Request;

/** Stock, purchasing, accounting and payroll. */
class BackOfficeController extends Controller
{
    // ---- Stock ----

    public function stock(Request $r)
    {
        return view('app.stock.index', ['items' => InventoryItem::with('levels.warehouse')->where('is_active', true)->when($r->q, fn ($q, $v) => $q->where('name', 'like', "%$v%"))->orderBy('name')->paginate(50)->withQueryString(), 'warehouses' => Warehouse::all(), 'all' => InventoryItem::where('is_active', true)->orderBy('name')->get(), 'moves' => StockMove::with('inventoryItem', 'warehouse')->latest('id')->limit(25)->get(), 'low' => InventoryService::lowStock()->pluck('id')->all()]);
    }

    public function move(Request $r, InventoryService $svc)
    {
        $d = $r->validate(['action' => 'required|in:opening,issue,transfer,count,adjustment', 'inventory_item_id' => $this->mine(InventoryItem::class), 'warehouse_id' => $this->mine(Warehouse::class), 'to_warehouse_id' => $this->mine(Warehouse::class, true), 'quantity' => 'required|numeric|min:-1000000|max:1000000|'.($r->input('action') === 'count' ? 'typed' : 'not_in:0'), 'unit_cost' => 'nullable|numeric|min:0|required_if:action,opening', 'department' => 'nullable|string|max:80', 'note' => 'nullable|string|max:190']);
        $i = InventoryItem::findOrFail($d['inventory_item_id']);
        $w = Warehouse::findOrFail($d['warehouse_id']);
        if ($d['action'] !== 'adjustment' && (float) $d['quantity'] < 0) throw new DomainException('Quantity cannot be negative.');
        match ($d['action']) {
            'opening' => $svc->move($i, $w, $d['quantity'], 'opening', ['unit_cost' => $d['unit_cost'], 'note' => $d['note'] ?? null]),
            'issue' => $svc->move($i, $w, Money::neg($d['quantity']), 'issue', ['department' => $d['department'] ?? null, 'note' => $d['note'] ?? null]),
            'adjustment' => $svc->move($i, $w, $d['quantity'], 'adjustment', ['note' => $d['note'] ?? null]),
            'count' => $svc->count($i, $w, $d['quantity']),
            'transfer' => $svc->transfer($i, $w, Warehouse::findOrFail($d['to_warehouse_id'] ?? 0), $d['quantity']),
        };
        return $this->ok('Stock updated.');
    }

    public function orders() { return view('app.stock.orders', ['rows' => PurchaseOrder::with('supplier', 'warehouse', 'lines.inventoryItem')->latest('id')->paginate(20), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'warehouses' => Warehouse::all(), 'items' => InventoryItem::where('is_active', true)->orderBy('name')->get(), 'bills' => SupplierInvoice::with('supplier')->latest('id')->limit(30)->get(), 'banks' => BankAccount::where('is_active', true)->get()]); }

    public function order(Request $r, InventoryService $svc)
    {
        $po = $svc->order($r->validate(['supplier_id' => $this->mine(Supplier::class), 'warehouse_id' => $this->mine(Warehouse::class), 'currency' => $this->currencyRule(), 'note' => 'nullable|string|max:190', 'lines' => 'required|array|min:1|max:100', 'lines.*.inventory_item_id' => $this->mine(InventoryItem::class), 'lines.*.quantity' => 'required|numeric|gt:0', 'lines.*.unit_cost' => 'required|numeric|min:0']));
        return $this->ok("{$po->number} sent for approval.");
    }

    public function orderAct(Request $r, PurchaseOrder $order, string $action, InventoryService $svc)
    {
        if ($action === 'receive') { $svc->receive($order, $r->validate(['received' => 'required|array', 'received.*' => 'nullable|numeric|min:0'])['received']); return $this->ok('Goods received into stock.'); }
        abort_unless($r->user()->allowed('procurement.approve'), 403);
        $svc->decideOrder($order, $action === 'approve');
        return $this->ok("{$order->number} ".($action === 'approve' ? 'approved' : 'rejected').'.');
    }

    public function bill(Request $r, InventoryService $svc)
    {
        $svc->bill($r->validate(['supplier_id' => $this->mine(Supplier::class), 'purchase_order_id' => $this->mine(PurchaseOrder::class, true), 'number' => 'required|string|max:60', 'invoice_date' => 'required|date', 'due_on' => 'required|date|after_or_equal:invoice_date', 'currency' => $this->currencyRule(), 'net' => self::MONEY_ABOVE_ZERO, 'tax' => self::MONEY]));
        return $this->ok('Supplier invoice recorded.');
    }

    public function payBill(Request $r, SupplierInvoice $bill, InventoryService $svc)
    {
        abort_unless($r->user()->allowed('procurement.approve'), 403);
        $d = $r->validate(['amount' => self::MONEY, 'bank_account_id' => $this->mine(BankAccount::class)]);
        $svc->payBill($bill, $d['amount'], (int) $d['bank_account_id']);
        return $this->ok('Payment recorded.');
    }

    // ---- Accounting ----

    public function journal(Request $r)
    {
        return view('app.finance.journal', ['rows' => JournalEntry::with('lines.account', 'poster')->when($r->q, fn ($q, $v) => $q->where(fn ($q) => $q->where('memo', 'like', "%$v%")->orWhere('number', 'like', "%$v%")))->when($r->account, fn ($q, $v) => $q->whereHas('lines', fn ($q) => $q->where('account_id', $v)))->when($r->from, fn ($q, $v) => $q->where('entry_date', '>=', $v))->when($r->to, fn ($q, $v) => $q->where('entry_date', '<=', $v))->latest('id')->paginate(20)->withQueryString(), 'accounts' => Account::where('is_active', true)->orderBy('code')->get()]);
    }

    public function post(Request $r, LedgerService $svc)
    {
        $d = $r->validate(['entry_date' => 'required|date', 'memo' => 'required|string|max:200', 'lines' => 'required|array|min:2|max:100', 'lines.*.account_id' => $this->mine(Account::class), 'lines.*.debit' => 'nullable|numeric|min:0', 'lines.*.credit' => 'nullable|numeric|min:0', 'lines.*.department' => 'nullable|string|max:80']);
        $e = $svc->post($d['memo'], $d['entry_date'], array_map(fn ($l) => ['account' => (int) $l['account_id'], 'debit' => $l['debit'] ?? 0, 'credit' => $l['credit'] ?? 0, 'department' => $l['department'] ?? null], $d['lines']), ['property_id' => $this->property()->id]);
        return $this->ok("Entry {$e->number} posted.");
    }

    public function reverseEntry(Request $r, JournalEntry $entry, LedgerService $svc)
    {
        if ($entry->source_type && $entry->source_type !== 'JournalEntry') throw new DomainException('This entry came from an operation. Reverse it there (refund, credit note, cancellation) so records stay matched.');
        $svc->reverse($entry, $r->validate(['reason' => 'required|string|max:120'])['reason']);
        return $this->ok('Entry reversed.');
    }

    public function statements(Request $r, LedgerService $svc)
    {
        $from = $r->date('from')?->toDateString() ?? now()->startOfYear()->toDateString();
        $to = $r->date('to')?->toDateString() ?? now()->toDateString();
        $prop = $r->integer('property_id') ?: null;
        return view('app.finance.statements', ['s' => $svc->statements($from, $to, $prop), 'tb' => $svc->trialBalance(null, $to, $prop), 'from' => $from, 'to' => $to, 'prop' => $prop, 'periods' => AccountingPeriod::orderByDesc('starts_on')->limit(24)->get()]);
    }

    public function period(Request $r)
    {
        $m = \Carbon\CarbonImmutable::parse($r->validate(['month' => 'required|date_format:Y-m'])['month'].'-01');
        $p = AccountingPeriod::firstOrNew(['starts_on' => $m->toDateString()], ['ends_on' => $m->endOfMonth()->toDateString()]);
        $p->fill(['status' => $p->status === 'closed' ? 'open' : 'closed', 'closed_by' => $r->user()->id])->save();
        return $this->ok($m->format('F Y')." is now {$p->status}.");
    }

    public function expenses() { return view('app.finance.expenses', ['rows' => Expense::with('account', 'supplier', 'bankAccount')->latest('id')->paginate(25), 'accounts' => Account::where(['type' => 'expense', 'is_active' => true])->orderBy('code')->get(), 'banks' => BankAccount::where('is_active', true)->get(), 'suppliers' => Supplier::orderBy('name')->get()]); }

    public function expense(Request $r, ExpenseService $svc)
    {
        $e = $svc->submit($r->validate(['account_id' => $this->mine(Account::class), 'supplier_id' => $this->mine(Supplier::class, true), 'bank_account_id' => $this->mine(BankAccount::class), 'spent_on' => 'required|date|before_or_equal:tomorrow', 'description' => 'required|string|max:200', 'amount' => self::MONEY_ABOVE_ZERO, 'tax' => ['required', 'numeric', 'min:0', 'lte:amount']]) + ['property_id' => $this->property()->id]);
        return $this->ok("{$e->number} sent for approval.");
    }

    public function decideExpense(Request $r, Expense $expense, ExpenseService $svc) { $svc->decide($expense, $r->input('decision') === 'approve'); return $this->ok('Expense updated.'); }

    public function bank(Request $r, ExpenseService $svc)
    {
        $accounts = BankAccount::where('is_active', true)->get();
        $a = $accounts->firstWhere('id', (int) $r->account) ?? $accounts->firstWhere('kind', 'bank') ?? $accounts->first();
        $lines = $a ? BankLine::with('journalLine.journalEntry')->where('bank_account_id', $a->id)->latest('posted_on')->paginate(40)->withQueryString() : collect();
        $bal = $a ? app(LedgerService::class)->trialBalance(null, now()->toDateString()) : [];
        $ledger = $a ? (\App\Models\JournalLine::where('account_id', $a->account_id)->where('currency', $a->currency)->sum('currency_amount')) : 0;
        return view('app.finance.bank', ['accounts' => $accounts, 'a' => $a, 'lines' => $lines, 'ledger' => $ledger, 'statement' => $a ? BankLine::where('bank_account_id', $a->id)->sum('amount') : 0, 'candidates' => $a ? collect($lines->items())->whereNull('journal_line_id')->mapWithKeys(fn ($l) => [$l->id => $svc->candidates($a, $l)]) : collect()]);
    }

    public function import(Request $r, BankAccount $account, ExpenseService $svc)
    {
        $r->validate(['file' => 'required|file|mimes:csv,txt|max:5120']);
        [$n, $dup, $m] = $svc->importStatement($account, $r->file('file')->getRealPath());
        return $this->ok("$n lines added, $dup already there, $m matched automatically.");
    }

    public function match(Request $r, BankLine $line, ExpenseService $svc) { $svc->match($line, (int) $r->validate(['journal_line_id' => 'required|integer'])['journal_line_id']); return $this->ok('Matched.'); }

    // ---- Payroll and leave ----

    public function payroll() { return view('app.people.payroll', ['rows' => PayrollRun::latest('period')->paginate(12), 'banks' => BankAccount::where(['is_active' => true, 'currency' => Tenancy::current()->tenant()->currency])->get(), 'rule' => \App\Models\StatutoryRule::for(Tenancy::current()->tenant()->country, now()->toDateString())]); }
    public function draft(Request $r, PayrollService $svc) { $run = $svc->draft($r->validate(['period' => 'required|date_format:Y-m'])['period']); return $this->ok("Payroll for {$run->period} calculated.", route('app.payroll.show', $run)); }
    public function run(PayrollRun $run) { return view('app.people.run', ['run' => $run->load('payslips.employee'), 'banks' => BankAccount::where(['is_active' => true, 'currency' => $run->currency])->get()]); }
    public function approveRun(PayrollRun $run, PayrollService $svc) { $svc->approve($run); return $this->ok('Payroll approved and posted.'); }
    public function payRun(Request $r, PayrollRun $run, PayrollService $svc) { $svc->pay($run, (int) $r->validate(['bank_account_id' => $this->mine(BankAccount::class)])['bank_account_id']); return $this->ok('Payroll marked as paid.'); }

    public function payslip(Request $r, Payslip $payslip)
    {
        $e = Employee::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->findOrFail($payslip->employee_id);
        $own = (int) $e->user_id === (int) $r->user()->id && in_array($payslip->payrollRun->status, ['approved', 'paid']);
        abort_unless($own || $r->user()->allowed('payroll.view'), 403);
        return response(ExportService::pdf('pdf.payslip', ['s' => $payslip, 'e' => $e, 'run' => $payslip->payrollRun]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"payslip-{$e->code}-{$payslip->payrollRun->period}.pdf\""]);
    }

    public function leave() { return view('app.people.leave', ['rows' => LeaveRequest::with('employee')->whereHas('employee')->latest('id')->paginate(25)]); }

    public function decideLeave(Request $r, LeaveRequest $leave)
    {
        abort_unless(Employee::whereKey($leave->employee_id)->exists() && $leave->status === 'pending', 404);
        $ok = $r->input('decision') === 'approve';
        \Illuminate\Support\Facades\DB::transaction(function () use ($leave, $ok, $r) {
            $leave->update(['status' => $ok ? 'approved' : 'rejected', 'decided_by' => $r->user()->id]);
            if ($ok) for ($d = $leave->starts_on->toImmutable(); $d <= $leave->ends_on; $d = $d->addDay()) {
                if ($d->isSunday()) continue;
                \App\Models\Attendance::updateOrCreate(['employee_id' => $leave->employee_id, 'work_date' => $d->toDateString()], ['status' => $leave->type === 'unpaid' ? 'unpaid_leave' : ($leave->type === 'sick' ? 'sick' : 'paid_leave'), 'hours' => 0]);
            }
        });
        return $this->ok('Leave '.$leave->status.'.');
    }
}
