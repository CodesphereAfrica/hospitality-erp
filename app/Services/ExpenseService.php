<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** Expenses, cashier shifts, bank reconciliation and depreciation. */
class ExpenseService
{
    public function __construct(private LedgerService $ledger, private FxService $fx) {}

    public function submit(array $d): Expense
    {
        $acct = BankAccount::findOrFail($d['bank_account_id']);
        return DB::transaction(fn () => Expense::create($d + ['number' => Sequence::next('expense', 'EX'), 'currency' => $acct->currency, 'created_by' => auth('web')->id()]));
    }

    public function decide(Expense $e, bool $ok): void
    {
        DB::transaction(function () use ($e, $ok) {
            $e = Expense::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'pending') throw new DomainException('This expense was already decided.');
            if ($ok && (int) $e->created_by === (int) auth('web')->id() && ! Tenancy::current()->tenant()->setting('allow_self_approval', false)) throw new DomainException('Someone other than the person who entered it must approve an expense.');
            if ($ok) {
                [$base, $rate] = $this->fx->toBase($e->amount, $e->currency, $e->spent_on->toDateString());
                $tax = $this->fx->convert($e->tax, $e->currency, Tenancy::current()->tenant()->currency, rate: $rate);
                $this->ledger->post("Expense {$e->number}: {$e->description}", $e->spent_on->toDateString(), [['account' => $e->account_id, 'debit' => Money::sub($base, $tax)], ['account' => 'vat_input', 'debit' => $tax], ['account' => $e->bankAccount->account_id, 'credit' => $base, 'currency' => $e->currency, 'currency_amount' => Money::neg($e->amount)]], ['property_id' => $e->property_id, 'source' => $e, 'dedupe' => "expense:{$e->id}"]);
            }
            $e->update(['status' => $ok ? 'approved' : 'rejected', 'decided_by' => auth('web')->id()]);
        }, 3);
    }

    public function openShift(int $propertyId, mixed $float): CashierShift
    {
        if (CashierShift::where('user_id', auth('web')->id())->whereNull('closed_at')->exists()) throw new DomainException('You already have an open shift.');
        return CashierShift::create(['property_id' => $propertyId, 'user_id' => auth('web')->id(), 'opened_at' => now(), 'opening_float' => $float]);
    }

    /** Counted in base currency; cash taken in other currencies is included at its recorded value. */
    public function closeShift(CashierShift $s, mixed $counted): void
    {
        DB::transaction(function () use ($s, $counted) {
            $s = CashierShift::lockForUpdate()->findOrFail($s->id);
            if ($s->closed_at) throw new DomainException('This shift is already closed.');
            $in = Payment::where('cashier_shift_id', $s->id)->where('kind', '!=', 'refund')->sum('base_amount');
            $out = Payment::where('cashier_shift_id', $s->id)->where('kind', 'refund')->sum('base_amount');
            $expected = Money::sub(Money::add($s->opening_float, $in), $out);
            $var = Money::round(Money::sub($counted, $expected), Tenancy::current()->tenant()->currency);
            $s->update(['closed_at' => now(), 'expected_cash' => $expected, 'counted_cash' => $counted, 'variance' => $var]);
            if (! Money::isZero($var)) $this->ledger->post("Cash count variance, shift {$s->id}", now()->toDateString(), [['account' => 'cash', 'debit' => $var], ['account' => 'cash_variance', 'credit' => $var]], ['property_id' => $s->property_id, 'source' => $s, 'dedupe' => "shift:{$s->id}"]);
        }, 3);
        $s->refresh();
    }

    /** CSV columns: date, description, amount, reference. Re-importing the same file adds nothing. */
    public function importStatement(BankAccount $a, string $path): array
    {
        $h = fopen($path, 'r');
        $head = array_map(fn ($x) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $x))), fgetcsv($h, escape: '') ?: []);
        if (array_diff(['date', 'description', 'amount'], $head)) throw new DomainException('The file needs the columns: date, description, amount, reference.');
        $n = $dup = 0;
        $seen = [];
        DB::transaction(function () use ($h, $head, $a, &$n, &$dup, &$seen) {
            for ($line = 2; ($row = fgetcsv($h, escape: '')) !== false; $line++) {
                if (count(array_filter($row, fn ($x) => trim((string) $x) !== '')) === 0) continue;
                $r = array_combine($head, array_pad(array_slice($row, 0, count($head)), count($head), null));
                $amt = str_replace([',', ' '], '', (string) $r['amount']);
                $d = date_create_immutable((string) $r['date']);
                if (! $d || ! is_numeric($amt)) throw new DomainException("Line $line has an invalid date or amount.");
                $key = implode('|', [$d->format('Y-m-d'), $r['description'], $amt, $r['reference'] ?? '']);
                $seen[$key] = ($seen[$key] ?? 0) + 1; // identical lines inside one file are real
                $l = BankLine::firstOrCreate(['bank_account_id' => $a->id, 'import_hash' => hash('sha256', $key.'#'.$seen[$key])], ['posted_on' => $d->format('Y-m-d'), 'description' => mb_substr((string) $r['description'], 0, 250), 'reference' => $r['reference'] ?? null, 'amount' => $amt]);
                $l->wasRecentlyCreated ? $n++ : $dup++;
            }
        });
        return [$n, $dup, $this->autoMatch($a)];
    }

    /** Match on exact amount in the account's currency within four days; ambiguous lines are left for a person. */
    public function autoMatch(BankAccount $a): int
    {
        $n = 0;
        foreach (BankLine::where('bank_account_id', $a->id)->whereNull('journal_line_id')->get() as $l) {
            $c = $this->candidates($a, $l)->filter(fn ($j) => abs($j->journalEntry->entry_date->diffInDays($l->posted_on)) <= 4);
            if ($c->count() === 1) { $l->update(['journal_line_id' => $c->first()->id]); $n++; }
        }
        return $n;
    }

    public function candidates(BankAccount $a, BankLine $l)
    {
        return JournalLine::with('journalEntry')->where('account_id', $a->account_id)->where('currency', $a->currency)->where('currency_amount', $l->amount)->whereNotIn('id', BankLine::whereNotNull('journal_line_id')->select('journal_line_id'))->get();
    }

    public function match(BankLine $l, int $journalLineId): void
    {
        $j = $this->candidates($l->bankAccount, $l)->firstWhere('id', $journalLineId) ?? throw new DomainException('That entry does not match this line.');
        $l->update(['journal_line_id' => $j->id]);
    }

    /** Straight line, one entry per asset per month. */
    public function depreciate(string $month): int
    {
        $end = \Carbon\CarbonImmutable::parse("$month-01")->endOfMonth()->toDateString();
        $n = 0;
        foreach (Asset::where('is_active', true)->whereNotNull('useful_life_months')->where('useful_life_months', '>', 0)->where('purchased_on', '<=', $end)->where(fn ($q) => $q->whereNull('depreciated_to')->orWhere('depreciated_to', '<', $end))->get() as $a) {
            $left = Money::sub(Money::sub($a->cost, $a->salvage_value), $a->accumulated_depreciation);
            if (Money::cmp($left, 0) <= 0) continue;
            $amt = Money::round(Money::div(Money::sub($a->cost, $a->salvage_value), $a->useful_life_months), Tenancy::current()->tenant()->currency);
            if (Money::cmp($amt, $left) > 0) $amt = $left;
            DB::transaction(function () use ($a, $amt, $end, $month) {
                $this->ledger->post("Depreciation $month: {$a->name}", $end, [['account' => 'depreciation', 'debit' => $amt], ['account' => 'accumulated_depreciation', 'credit' => $amt]], ['property_id' => $a->property_id, 'source' => $a, 'dedupe' => "dep:{$a->id}:$month"]);
                $a->update(['accumulated_depreciation' => Money::add($a->accumulated_depreciation, $amt), 'depreciated_to' => $end]);
            }, 3);
            $n++;
        }
        return $n;
    }
}
