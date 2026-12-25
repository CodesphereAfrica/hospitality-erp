<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use App\Models\StatutoryRule;
use App\Support\Money;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Pay is computed from a dated rule set for the employer's country. Each run stores the rules it used. */
class PayrollService
{
    public function __construct(private LedgerService $ledger, private PaymentService $payments) {}

    public function draft(string $period): PayrollRun
    {
        $t = Tenancy::current()->tenant();
        $from = CarbonImmutable::parse("$period-01");
        $to = $from->endOfMonth()->startOfDay();
        $rule = StatutoryRule::for($t->country, $to->toDateString()) ?? throw new DomainException("No payroll rules are set up for country {$t->country}. The platform administrator must add them first.");
        return DB::transaction(function () use ($t, $period, $from, $to, $rule) {
            $run = PayrollRun::where('period', $period)->lockForUpdate()->first();
            if ($run && $run->status !== 'draft') throw new DomainException("Payroll for $period is already {$run->status}.");
            $run ??= new PayrollRun(['period' => $period]);
            $run->fill(['country' => $t->country, 'currency' => $t->currency, 'rules' => ['label' => $rule->label, 'effective_from' => $rule->effective_from->toDateString(), 'source' => $rule->source] + $rule->config, 'created_by' => auth('web')->id()])->save();
            $run->payslips()->delete();
            $sum = ['gross' => '0', 'employee_deductions' => '0', 'employer_contributions' => '0', 'net' => '0'];
            $people = Employee::where('hired_on', '<=', $to->toDateString())->where(fn ($q) => $q->whereNull('ended_on')->orWhere('ended_on', '>=', $from->toDateString()))->where('status', '!=', 'suspended')->orderBy('code')->get();
            if ($people->isEmpty()) throw new DomainException('There are no employees to pay in this period.');
            foreach ($people as $e) {
                $x = $this->compute($this->earnings($e, $from, $to, $t), $rule->config, $t->currency, PayrollAdjustment::where(['employee_id' => $e->id, 'period' => $period, 'kind' => 'deduction'])->get(['description', 'amount'])->toArray());
                if (Money::cmp($x['net'], 0) < 0) throw new DomainException("Deductions for {$e->first_name} {$e->last_name} exceed their pay.");
                $run->payslips()->create(['employee_id' => $e->id, 'gross' => $x['gross'], 'taxable' => $x['taxable'], 'net' => $x['net'], 'employer_total' => $x['employer_total'], 'breakdown' => $x]);
                $sum = ['gross' => Money::add($sum['gross'], $x['gross']), 'employee_deductions' => Money::add($sum['employee_deductions'], $x['deductions_total']), 'employer_contributions' => Money::add($sum['employer_contributions'], $x['employer_total']), 'net' => Money::add($sum['net'], $x['net'])];
            }
            $run->update($sum);
            return $run;
        }, 3);
    }

    /** @return array<string,string> label => amount, with keys basic, housing, transport, other, overtime, adjustments */
    public function earnings(Employee $e, CarbonImmutable $from, CarbonImmutable $to, $t): array
    {
        $att = Attendance::where('employee_id', $e->id)->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->get();
        $otHours = $att->sum('overtime_hours');
        $mult = $t->setting('overtime_multiplier', '1.5');
        $monthHours = $t->setting('hours_per_month', 195);
        if ($e->pay_type === 'monthly') {
            $start = max($from->toDateString(), $e->hired_on->toDateString());
            $end = min($to->toDateString(), $e->ended_on?->toDateString() ?? '9999-12-31');
            $share = Money::div(CarbonImmutable::parse($start)->diffInDays($end) + 1, $from->daysInMonth);
            $unpaid = Money::div($att->where('status', 'unpaid_leave')->count(), $t->setting('working_days', 26));
            $share = Money::sub($share, $unpaid);
            if (Money::cmp($share, 0) < 0) $share = '0';
            $basic = Money::mul($e->basic_salary, $share);
            $ot = Money::mul(Money::mul(Money::div($e->basic_salary, $monthHours), $mult), $otHours);
        } else {
            $share = '1';
            $units = $e->pay_type === 'hourly' ? $att->where('status', 'present')->sum('hours') : $att->where('status', 'present')->count();
            $basic = Money::mul($e->basic_salary, $units);
            $ot = Money::mul(Money::mul($e->pay_type === 'hourly' ? $e->basic_salary : Money::div($e->basic_salary, 8), $mult), $otHours);
        }
        $adj = PayrollAdjustment::where(['employee_id' => $e->id, 'period' => $from->format('Y-m'), 'kind' => 'allowance'])->get();
        return ['basic' => Money::round($basic, $t->currency), 'housing' => Money::round(Money::mul($e->housing_allowance, $share), $t->currency), 'transport' => Money::round(Money::mul($e->transport_allowance, $share), $t->currency), 'other' => Money::round(Money::mul($e->other_allowance, $share), $t->currency), 'overtime' => Money::round($ot, $t->currency), 'adjustments' => Money::round(Money::sum($adj, 'amount'), $t->currency)];
    }

    /** Pure calculation: same inputs and rules always give the same payslip. */
    public function compute(array $earnings, array $cfg, string $currency, array $deductions = []): array
    {
        $r = fn ($v) => Money::round($v, $currency);
        $gross = $r(Money::add(...array_values($earnings)));
        $base = fn (string $b) => match ($b) { 'basic' => $earnings['basic'], 'gross_ex_transport' => Money::sub($gross, $earnings['transport'] ?? 0), default => $gross };
        $emp = [];
        $er = [];
        $deductible = '0';
        foreach ($cfg['contributions'] ?? [] as $c) {
            $b = $base($c['base'] ?? 'gross');
            if (Money::cmp($c['employee'] ?? 0, 0) > 0) {
                $emp[] = ['code' => $c['code'], 'name' => $c['name'], 'rate' => $c['employee'], 'amount' => $a = $r(Money::pct($b, $c['employee']))];
                if (! empty($c['tax_deductible'])) $deductible = Money::add($deductible, $a);
            }
            if (Money::cmp($c['employer'] ?? 0, 0) > 0) $er[] = ['code' => $c['code'], 'name' => $c['name'], 'rate' => $c['employer'], 'amount' => $r(Money::pct($b, $c['employer']))];
        }
        $taxable = Money::sub($gross, $deductible);
        $tax = '0';
        foreach ($cfg['income_tax'] ?? [] as $b) {
            if (Money::cmp($taxable, $b['from']) <= 0) break;
            $top = isset($b['to']) && Money::cmp($taxable, $b['to']) > 0 ? $b['to'] : $taxable;
            $tax = Money::add($tax, Money::pct(Money::sub($top, $b['from']), $b['rate']));
        }
        $tax = $r($tax);
        $net = Money::sub(Money::sub($gross, $tax), Money::sum($emp, 'amount'));
        foreach ($cfg['net_contributions'] ?? [] as $c) {
            $a = $r(Money::pct($net, $c['employee']));
            $emp[] = ['code' => $c['code'], 'name' => $c['name'], 'rate' => $c['employee'], 'amount' => $a];
        }
        $net = Money::sub(Money::sub(Money::sub($gross, $tax), Money::sum($emp, 'amount')), $other = $r(Money::sum($deductions, 'amount')));
        return ['earnings' => $earnings, 'gross' => $gross, 'taxable' => $r($taxable), 'income_tax' => $tax, 'employee' => $emp, 'employer' => $er, 'other_deductions' => $deductions, 'other_total' => $other, 'deductions_total' => $r(Money::add($tax, Money::sum($emp, 'amount'), $other)), 'employer_total' => $r(Money::sum($er, 'amount')), 'net' => $r($net)];
    }

    public function approve(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if ($run->status !== 'draft') throw new DomainException('This payroll is not a draft.');
            if ((int) $run->created_by === (int) auth('web')->id() && ! Tenancy::current()->tenant()->setting('allow_self_approval', false)) throw new DomainException('Someone other than the preparer must approve payroll.');
            $tax = $social = $other = '0';
            foreach ($run->payslips as $p) {
                $tax = Money::add($tax, $p->breakdown['income_tax']);
                $social = Money::add($social, Money::sum($p->breakdown['employee'], 'amount'));
                $other = Money::add($other, $p->breakdown['other_total']);
            }
            $this->ledger->post("Payroll {$run->period}", CarbonImmutable::parse("{$run->period}-01")->endOfMonth()->toDateString(), [
                ['account' => 'salaries', 'debit' => $run->gross], ['account' => 'employer_contributions', 'debit' => $run->employer_contributions],
                ['account' => 'paye_payable', 'credit' => $tax], ['account' => 'social_payable', 'credit' => Money::add($social, $run->employer_contributions)], ['account' => 'payroll_other', 'credit' => $other], ['account' => 'salaries_payable', 'credit' => $run->net],
            ], ['source' => $run, 'dedupe' => "payroll:{$run->id}"]);
            $run->update(['status' => 'approved', 'approved_by' => auth('web')->id()]);
        }, 3);
        $run->refresh();
    }

    public function pay(PayrollRun $run, int $bankAccountId): void
    {
        DB::transaction(function () use ($run, $bankAccountId) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if ($run->status !== 'approved') throw new DomainException('Approve the payroll first.');
            $acct = $this->payments->accountFor('bank', $run->currency, $bankAccountId);
            $this->ledger->post("Salaries paid {$run->period}", now()->toDateString(), [['account' => 'salaries_payable', 'debit' => $run->net], ['account' => $acct->account_id, 'credit' => $run->net]], ['source' => $run, 'dedupe' => "payroll-paid:{$run->id}"]);
            $run->update(['status' => 'paid']);
        }, 3);
        $run->refresh();
    }
}
