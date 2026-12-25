<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** Double-entry postings in the base currency. Entries are never edited: corrections are reversals. */
class LedgerService
{
    public const CHART = [
        ['1000', 'Cash on hand', 'asset', 'cash'], ['1010', 'Bank', 'asset', 'bank'], ['1020', 'Mobile money', 'asset', 'mobile'],
        ['1100', 'Guest ledger (in-house receivable)', 'asset', 'guest_ledger'], ['1110', 'City ledger (company receivable)', 'asset', 'city_ledger'],
        ['1200', 'Inventory', 'asset', 'inventory'], ['1300', 'Input VAT recoverable', 'asset', 'vat_input'],
        ['1500', 'Property and equipment', 'asset', 'fixed_assets'], ['1590', 'Accumulated depreciation', 'asset', 'accumulated_depreciation'],
        ['2000', 'Accounts payable', 'liability', 'payable'], ['2010', 'Goods received, not invoiced', 'liability', 'grni'],
        ['2100', 'Guest deposits', 'liability', 'deposits'], ['2200', 'Sales taxes payable', 'liability', 'tax_payable'],
        ['2300', 'Income tax withheld (PAYE)', 'liability', 'paye_payable'], ['2310', 'Social security payable', 'liability', 'social_payable'],
        ['2320', 'Net salaries payable', 'liability', 'salaries_payable'], ['2330', 'Other payroll deductions', 'liability', 'payroll_other'],
        ['2400', 'Tips payable', 'liability', 'tips_payable'],
        ['3000', 'Owner equity', 'equity', 'equity'], ['3100', 'Retained earnings', 'equity', 'retained'],
        ['4000', 'Room revenue', 'income', 'rev_accommodation'], ['4100', 'Food and beverage revenue', 'income', 'rev_fnb'],
        ['4200', 'Laundry revenue', 'income', 'rev_laundry'], ['4300', 'Other service revenue', 'income', 'rev_service'],
        ['4400', 'Fees (late, no-show, cancellation)', 'income', 'rev_fee'], ['4900', 'Exchange gains', 'income', 'fx_gain'],
        ['5000', 'Cost of sales', 'expense', 'cost_of_sales'], ['5100', 'Salaries and wages', 'expense', 'salaries'],
        ['5110', 'Employer social contributions', 'expense', 'employer_contributions'], ['5200', 'Operating supplies', 'expense', 'supplies'],
        ['5300', 'Repairs and maintenance', 'expense', 'repairs'], ['5400', 'Utilities', 'expense', null], ['5500', 'Marketing', 'expense', null],
        ['5600', 'Depreciation', 'expense', 'depreciation'], ['5700', 'Commissions', 'expense', null], ['5800', 'Stock variance', 'expense', 'stock_variance'],
        ['5900', 'Exchange losses', 'expense', 'fx_loss'], ['5950', 'General and administrative', 'expense', null], ['5990', 'Cash over and short', 'expense', 'cash_variance'],
    ];

    /**
     * @param array $lines each: account (key or id), debit|credit in base currency, currency?, currency_amount?, department?, memo?
     * @param array $o property_id?, folio_id?, source? (Model), dedupe?
     */
    public function post(string $memo, string $date, array $lines, array $o = []): JournalEntry
    {
        $base = Tenancy::current()->tenant()->currency;
        if (! empty($o['dedupe']) && ($old = JournalEntry::where('dedupe_key', $o['dedupe'])->first())) return $old;
        $rows = [];
        [$dr, $cr] = ['0', '0'];
        foreach ($lines as $l) {
            $v = Money::round(Money::sub($l['debit'] ?? 0, $l['credit'] ?? 0), $base); // signed: + debit, - credit
            if (Money::isZero($v)) continue;
            $pos = Money::cmp($v, 0) > 0;
            $debit = $pos ? $v : '0';
            $credit = $pos ? '0' : Money::neg($v);
            [$dr, $cr] = [Money::add($dr, $debit), Money::add($cr, $credit)];
            $rows[] = ['account_id' => $this->account($l['account'])->id, 'debit' => $debit, 'credit' => $credit, 'currency' => $l['currency'] ?? $base,
                'currency_amount' => $l['currency_amount'] ?? $v, 'department' => $l['department'] ?? null, 'memo' => $l['memo'] ?? null];
        }
        if (! $rows) throw new DomainException('Nothing to post.');
        if (Money::cmp($dr, $cr) !== 0) throw new DomainException("Entry does not balance: debit $dr, credit $cr.");
        if (AccountingPeriod::where('status', 'closed')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists()) {
            throw new DomainException("The accounting period containing $date is closed.");
        }
        return DB::transaction(function () use ($memo, $date, $rows, $o) {
            $e = JournalEntry::create(['number' => Sequence::next('journal', 'J', 7), 'entry_date' => $date, 'memo' => mb_substr($memo, 0, 250), 'property_id' => $o['property_id'] ?? null, 'folio_id' => $o['folio_id'] ?? null,
                'reverses_id' => $o['reverses_id'] ?? null, 'source_type' => isset($o['source']) ? class_basename($o['source']) : null, 'source_id' => $o['source']->id ?? null, 'posted_by' => auth('web')->id(), 'dedupe_key' => $o['dedupe'] ?? null]);
            foreach ($rows as $r) $e->lines()->create($r);
            return $e;
        }, 3);
    }

    public function reverse(JournalEntry $e, string $reason, ?string $date = null): JournalEntry
    {
        if ($e->reverses_id) throw new DomainException('A reversal cannot itself be reversed.');
        if (JournalEntry::where('reverses_id', $e->id)->exists()) throw new DomainException('This entry was already reversed.');
        return $this->post("Reversal of {$e->number}: $reason", $date ?? now()->toDateString(), $e->lines->map(fn ($l) => [
            'account' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit, 'currency' => $l->currency, 'currency_amount' => Money::neg($l->currency_amount), 'department' => $l->department,
        ])->all(), ['reverses_id' => $e->id, 'property_id' => $e->property_id, 'folio_id' => $e->folio_id, 'source' => $e]);
    }

    public function account(string|int $k): Account
    {
        $a = is_int($k) ? Account::find($k) : Account::where('key', $k)->first();
        return $a ?? throw new DomainException("Account '$k' is missing from the chart of accounts.");
    }

    /** Debit minus credit in base currency. */
    public function folioBalance(int $folioId, string $key): string
    {
        $r = JournalLine::where('account_id', $this->account($key)->id)->whereHas('journalEntry', fn ($q) => $q->where('folio_id', $folioId))->selectRaw('coalesce(sum(debit),0) d, coalesce(sum(credit),0) c')->first();
        return Money::sub($r->d, $r->c);
    }

    /** @return array<int,array{account:Account,debit:string,credit:string,balance:string}> */
    public function trialBalance(?string $from, string $to, ?int $propertyId = null): array
    {
        $sums = JournalLine::query()->join('journal_entries as e', fn ($j) => $j->on('e.id', '=', 'journal_lines.journal_entry_id'))
            ->when($from, fn ($q) => $q->where('e.entry_date', '>=', $from))->where('e.entry_date', '<=', $to)
            ->when($propertyId, fn ($q) => $q->where('e.property_id', $propertyId))
            ->when(Tenancy::current()->propertyIds(), fn ($q, $ids) => $q->whereIn('e.property_id', $ids))
            ->groupBy('account_id')->selectRaw('account_id, sum(debit) d, sum(credit) c')->get()->keyBy('account_id');
        $out = [];
        foreach (Account::orderBy('code')->get() as $a) {
            $s = $sums[$a->id] ?? null;
            if (! $s) continue;
            $out[] = ['account' => $a, 'debit' => $s->d, 'credit' => $s->c, 'balance' => Money::sub($s->d, $s->c)];
        }
        return $out;
    }

    public function statements(string $from, string $to, ?int $propertyId = null): array
    {
        $flip = fn ($r) => array_merge($r, ['amount' => Money::neg($r['balance'])]);
        $keep = fn ($r) => array_merge($r, ['amount' => $r['balance']]);
        $of = fn ($rows, $type) => array_values(array_filter($rows, fn ($r) => $r['account']->type === $type));
        $period = $this->trialBalance($from, $to, $propertyId);
        $all = $this->trialBalance(null, $to, $propertyId);
        $income = array_map($flip, $of($period, 'income'));
        $expense = array_map($keep, $of($period, 'expense'));
        $assets = array_map($keep, $of($all, 'asset'));
        $liab = array_map($flip, $of($all, 'liability'));
        $equity = array_map($flip, $of($all, 'equity'));
        $earned = Money::sub(Money::sum(array_map($flip, $of($all, 'income')), 'amount'), Money::sum(array_map($keep, $of($all, 'expense')), 'amount'));
        $sum = fn ($x) => Money::sum($x, 'amount');
        return [
            'income' => $income, 'expense' => $expense, 'total_income' => $sum($income), 'total_expense' => $sum($expense), 'profit' => Money::sub($sum($income), $sum($expense)),
            'assets' => $assets, 'liabilities' => $liab, 'equity' => $equity, 'earnings_to_date' => $earned,
            'total_assets' => $sum($assets), 'total_liabilities_equity' => Money::add($sum($liab), $sum($equity), $earned),
            'cash_flow' => $this->cashFlow($from, $to, $propertyId),
        ];
    }

    /** Direct method: movements on cash accounts grouped by what they were posted against. */
    private function cashFlow(string $from, string $to, ?int $propertyId): array
    {
        $cashIds = \App\Models\BankAccount::pluck('account_id')->merge(Account::whereIn('key', ['cash', 'bank', 'mobile'])->pluck('id'))->unique();
        $sum = fn ($q) => Money::sub((clone $q)->sum('debit'), (clone $q)->sum('credit'));
        $base = fn () => JournalLine::whereIn('account_id', $cashIds)->join('journal_entries as e', 'e.id', '=', 'journal_lines.journal_entry_id')->when($propertyId, fn ($q) => $q->where('e.property_id', $propertyId));
        $moves = $base()->whereBetween('e.entry_date', [$from, $to])->groupBy('e.source_type')->selectRaw("coalesce(e.source_type,'Manual entries') src, sum(debit) d, sum(credit) c")->get();
        $labels = ['Payment' => 'Received from guests, net of refunds', 'Expense' => 'Operating expenses', 'SupplierInvoice' => 'Paid to suppliers', 'PayrollRun' => 'Salaries paid', 'CashierShift' => 'Cash over and short', 'JournalEntry' => 'Reversals'];
        return ['opening' => $sum($base()->where('e.entry_date', '<', $from)), 'moves' => $moves->map(fn ($m) => ['label' => $labels[$m->src] ?? $m->src, 'amount' => Money::sub($m->d, $m->c)])->all(), 'closing' => $sum($base()->where('e.entry_date', '<=', $to))];
    }
}
