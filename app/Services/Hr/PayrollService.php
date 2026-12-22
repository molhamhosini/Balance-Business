<?php

namespace App\Services\Hr;

use App\Exceptions\AccountingException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeLeave;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Services\Pro\ProService;
use App\Support\Money;
use App\Support\Perm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Monthly payroll on a 30-day month.
 *  generate: one line per employee on the job in the month: basic, allowances, absence (unpaid leave and the days
 *            before hiring / after leaving), the advance installments due. Lines stay editable while the run is a draft.
 *  approve:  posts PAY-YYYY-#####: Dr basic salaries (6115) and allowances (6111); Cr each employee's account (7001 … under 7000)
 *            for deductions and Cr salaries payable (2122) for the net; plus the gratuity provision
 *            (Dr 6112 / Cr 2123) up to the liability of all employees at the month end.
 *  pay:      one payment voucher Dr salaries payable, Cr the bank / cash (draft unless the user can post).
 */
class PayrollService
{
    public function __construct(private PostingService $posting, private ProService $pro) {}

    public function generate(Company $company, int $year, int $month, ?int $branchId, User $user, bool $provision = true): PayrollRun
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        if ($month < 1 || $month > 12) {
            throw new AccountingException(__('Choose the month.'));
        }

        return DB::transaction(function () use ($company, $year, $month, $branchId, $user, $provision) {
            $clash = PayrollRun::where('company_id', $company->id)->where('year', $year)->where('month', $month)->where('status', '!=', 'cancelled')
                ->where(fn ($q) => $branchId ? $q->whereNull('branch_id')->orWhere('branch_id', $branchId) : $q)->lockForUpdate()->exists();
            if ($clash) {
                throw new AccountingException(__('A payroll for :m already exists. Cancel it first.', ['m' => sprintf('%04d-%02d', $year, $month)]));
            }
            $run = PayrollRun::create(['company_id' => $company->id, 'branch_id' => $branchId, 'year' => $year, 'month' => $month, 'status' => 'draft',
                'provision_gratuity' => $provision, 'created_by' => $user->id]);
            $from = $run->periodStart()->toDateString();
            $to = $run->periodEnd()->toDateString();
            $employees = Employee::where('company_id', $company->id)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->where(fn ($q) => $q->whereNull('hire_date')->orWhere('hire_date', '<=', $to))
                ->where(fn ($q) => $q->where('status', 'active')->orWhere(fn ($q) => $q->where('status', 'left')->where('left_date', '>=', $from)))
                ->whereDoesntHave('settlements', fn ($q) => $q->where('status', 'approved')->where('last_day', '<', $from))
                ->orderBy('code')->get();
            foreach ($employees as $e) {
                if ($e->wageCents() <= 0) {
                    continue;
                }
                $this->fillLine(new PayrollLine(['payroll_run_id' => $run->id, 'employee_id' => $e->id]), $e, $from, $to)->save();
            }
            if (! $run->lines()->exists()) {
                $run->delete();
                throw new AccountingException(__('No employee with a salary for :m. Enter the salaries in the employee files first.', ['m' => sprintf('%04d-%02d', $year, $month)]));
            }
            $this->totals($run);
            AuditLog::record('created', $run, null, ['period' => $run->period, 'lines' => $run->lines()->count()]);

            return $run;
        });
    }

    /** Fill a line from the employee's salary, leaves and advances. */
    public function fillLine(PayrollLine $line, Employee $e, string $from, string $to): PayrollLine
    {
        $basic = Money::toCents((string) $e->basic_salary);
        $allow = $e->allowancesCents();
        // days outside the employment, on a 30-day month
        $out = 0;
        if ($e->hire_date && $e->hire_date->gt(Carbon::parse($from))) {
            $out += (int) Carbon::parse($from)->diffInDays($e->hire_date);
        }
        if ($e->left_date && $e->left_date->lt(Carbon::parse($to))) {
            $out += (int) $e->left_date->diffInDays(Carbon::parse($to));
        }
        $leaves = EmployeeLeave::where('employee_id', $e->id)->approved()->overlapping($from, $to)->get();
        $unpaid = $leaves->filter(fn ($l) => ! EmployeeLeave::isPaidType($l->type))->sum(fn ($l) => $l->daysWithin($from, $to));
        $paidLeave = $leaves->filter(fn ($l) => EmployeeLeave::isPaidType($l->type))->sum(fn ($l) => $l->daysWithin($from, $to));
        $daysInMonth = Carbon::parse($to)->day;
        $absentDays = min(30, (int) round(($out + $unpaid) * 30 / $daysInMonth));
        $absence = (int) round(($basic + $allow) * $absentDays / 30);

        $line->fill([
            'days' => 30 - $absentDays, 'leave_days' => min(30, $paidLeave),
            'basic' => Money::fromCents($basic), 'allowances' => Money::fromCents($allow), 'absence' => Money::fromCents($absence),
            'advance_deduction' => Money::fromCents(min($this->advanceDue($e, $to), max(0, $basic + $allow - $absence))),
        ]);

        return $line;
    }

    /** Installments due by the month end on advances that were paid, not yet fully deducted. */
    public function advanceDue(Employee $e, string $to): int
    {
        $due = 0;
        foreach ($this->openAdvances($e, $to) as $a) {
            $due += min(Money::toCents((string) $a->installmentAmount()), $this->remaining($a));
        }

        return $due;
    }

    private function openAdvances(Employee $e, string $to)
    {
        return EmployeeAdvance::where('employee_id', $e->id)->where('status', 'paid')->orderBy('date')->orderBy('id')->get()
            ->filter(fn (EmployeeAdvance $a) => $a->voucherIsLive() && $this->remaining($a) > 0
                && ($a->first_deduction ?? $a->date->copy()->addMonthNoOverflow()->startOfMonth())->lte(Carbon::parse($to)->endOfMonth()));
    }

    private function remaining(EmployeeAdvance $a): int
    {
        return Money::toCents((string) $a->amount) - Money::toCents((string) $a->deducted);
    }

    public function updateLine(PayrollLine $line, array $data, User $user): PayrollLine
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        if ($line->run->status !== 'draft') {
            throw new AccountingException(__('Only a draft payroll can be changed.'));
        }
        foreach (PayrollLine::AMOUNTS as $f) {
            if (array_key_exists($f, $data)) {
                $c = Money::toCents((string) ($data[$f] ?? 0));
                if ($c < 0) {
                    throw new AccountingException(__('Amounts cannot be negative.'));
                }
                $line->{$f} = Money::fromCents($c);
            }
        }
        $line->fill(array_intersect_key($data, array_flip(['days', 'leave_days', 'notes'])));
        $line->save();
        $this->totals($line->run);

        return $line;
    }

    /** Re-read salaries, leaves and advances for every line of a draft. */
    public function refresh(PayrollRun $run, User $user): PayrollRun
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        if ($run->status !== 'draft') {
            throw new AccountingException(__('Only a draft payroll can be changed.'));
        }
        DB::transaction(function () use ($run) {
            foreach ($run->lines()->with('employee')->get() as $l) {
                $keep = $l->only(['overtime', 'additions', 'other_deduction', 'notes']);
                $this->fillLine($l, $l->employee, $run->periodStart()->toDateString(), $run->periodEnd()->toDateString())->fill($keep)->save();
            }
            $this->totals($run);
        });

        return $run->fresh();
    }

    public function totals(PayrollRun $run): void
    {
        $lines = $run->lines()->get();
        $run->forceFill([
            'gross' => Money::fromCents($lines->sum(fn ($l) => $l->cents('gross'))),
            'deductions' => Money::fromCents($lines->sum(fn ($l) => $l->deductionsCents())),
            'net' => Money::fromCents($lines->sum(fn ($l) => $l->cents('net'))),
        ])->save();
    }

    public function approve(PayrollRun $run, User $user, ?string $date = null): PayrollRun
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);

        return DB::transaction(function () use ($run, $user, $date) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'draft') {
                throw new AccountingException(__('Only a draft payroll can be approved.'));
            }
            $company = $run->company;
            $acc = fn (string $key) => $company->systemAccount($key)
                ?? throw new AccountingException(__('The chart of accounts has no account for :a. Bind it in the chart of accounts.', ['a' => \App\Models\Account::SYSTEM_KEYS[$key] ?? $key]));
            $date ??= $run->periodEnd()->toDateString();
            $desc = __('Payroll').' '.$run->period_label;
            $lines = [];
            $basic = 0;
            $allow = 0;
            $net = 0;
            foreach ($run->lines()->with('employee.party')->get() as $l) {
                if ($l->cents('net') < 0) {
                    throw new AccountingException(__('The net salary of :e is negative. Lower the deductions.', ['e' => $l->employee->name]));
                }
                $b = $l->basicEarnedCents();
                $basic += $b;
                $allow += $l->cents('gross') - $b;
                $net += $l->cents('net');
                if ($l->deductionsCents() > 0) {
                    $party = $this->pro->employeeParty($l->employee);
                    $lines[] = ['account_id' => $party->account_id, 'party_id' => $party->id, 'debit' => 0, 'credit' => Money::fromCents($l->deductionsCents()),
                        'description' => $desc.' — '.__('Deducted from the salary of :e', ['e' => $l->employee->name])];
                }
                $this->deductAdvances($l, $date);
            }
            if ($basic + $allow <= 0) {
                throw new AccountingException(__('The payroll is empty.'));
            }
            array_unshift($lines, ...array_values(array_filter([
                $basic > 0 ? ['account_id' => $acc('basic_salaries')->id, 'debit' => Money::fromCents($basic), 'credit' => 0, 'description' => $desc.' — '.__('Basic salaries')] : null,
                $allow > 0 ? ['account_id' => $acc('allowances')->id, 'debit' => Money::fromCents($allow), 'credit' => 0, 'description' => $desc.' — '.__('Allowances')] : null,
            ])));
            if ($net > 0) {
                $lines[] = ['account_id' => $acc('salaries_payable')->id, 'debit' => 0, 'credit' => Money::fromCents($net), 'description' => $desc.' — '.__('Net salaries payable')];
            }
            $provision = 0;
            if ($run->provision_gratuity) {
                $provision = $this->provisionNeeded($company, $run->periodEnd()->toDateString());
                if ($provision !== 0) {
                    $exp = $acc('gratuity_expense')->id;
                    $liab = $acc('gratuity_payable')->id;
                    $d = __('End-of-service gratuity provision').' '.$run->period_label;
                    $lines[] = ['account_id' => $provision > 0 ? $exp : $liab, 'debit' => Money::fromCents(abs($provision)), 'credit' => 0, 'description' => $d];
                    $lines[] = ['account_id' => $provision > 0 ? $liab : $exp, 'debit' => 0, 'credit' => Money::fromCents(abs($provision)), 'description' => $d];
                }
            }
            $branch = $run->branch_id ?? $this->pro->branchId($company->id, null);
            $entry = $this->posting->postGenerated($run, 'payroll', 'PAY', ['company_id' => $company->id, 'branch_id' => $branch, 'date' => $date, 'description' => $desc], $lines, $user);
            $run->forceFill(['status' => 'approved', 'journal_entry_id' => $entry->id, 'approved_by' => $user->id, 'approved_at' => now(), 'gratuity_provision' => Money::fromCents($provision)])->save();
            AuditLog::record('approved', $run, ['status' => 'draft'], ['status' => 'approved', 'entry' => $entry->number, 'net' => $run->net]);

            return $run;
        });
    }

    /** Gratuity liability of everyone on the job at $asOf, less what the provision account already holds (fils; negative releases). */
    public function provisionNeeded(Company $company, string $asOf): int
    {
        $liability = Employee::where('company_id', $company->id)->where(fn ($q) => $q->where('status', 'active')->orWhere('left_date', '>', $asOf))
            ->whereDoesntHave('settlements', fn ($q) => $q->where('status', 'approved'))->get()
            ->sum(fn (Employee $e) => Entitlements::gratuity($e, $asOf)['amount']);
        $account = $company->systemAccount('gratuity_payable');
        $r = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $account?->id)->whereIn('e.status', ['posted', 'reversed'])->where('e.date', '<=', $asOf)
            ->selectRaw('COALESCE(SUM(l.credit),0) c, COALESCE(SUM(l.debit),0) d')->first();
        $held = Money::toCents((string) $r->c) - Money::toCents((string) $r->d);

        return $liability - $held;
    }

    /** Spread the line's advance deduction over the employee's open advances, oldest first. */
    private function deductAdvances(PayrollLine $l, string $date): void
    {
        $left = $l->cents('advance_deduction');
        $alloc = [];
        foreach ($this->openAdvances($l->employee, $date) as $a) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, $this->remaining($a));
            $a->forceFill(['deducted' => Money::fromCents(Money::toCents((string) $a->deducted) + $take)])->save();
            $alloc[$a->id] = Money::fromCents($take);
            $left -= $take;
        }
        // a deduction larger than the open advances still reduces what the employee owes on their account
        $l->forceFill(['advance_allocations' => $alloc])->saveQuietly();
    }

    /** Cancel: a draft is deleted; an approved payroll whose voucher is not live is reversed and its advance deductions undone. */
    public function cancel(PayrollRun $run, User $user, string $reason): PayrollRun
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);

        return DB::transaction(function () use ($run, $user, $reason) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === 'cancelled') {
                return $run;
            }
            if ($run->voucherIsLive()) {
                throw new AccountingException(__('Cancel the payment voucher :v first.', ['v' => $run->voucher->display_number]));
            }
            if ($run->status === 'approved') {
                if ($run->journalEntry && $run->journalEntry->status === 'posted') {
                    $this->posting->reverse($run->journalEntry, $user, $reason, system: true);
                }
                foreach ($run->lines as $l) {
                    foreach ($l->advance_allocations ?? [] as $id => $amt) {
                        if ($a = EmployeeAdvance::find($id)) {
                            $a->forceFill(['deducted' => Money::fromCents(max(0, Money::toCents((string) $a->deducted) - Money::toCents((string) $amt)))])->save();
                        }
                    }
                }
            }
            $before = $run->status;
            $run->forceFill(['status' => 'cancelled'])->save();
            AuditLog::record('cancelled', $run, ['status' => $before], ['status' => 'cancelled'], $reason);

            return $run->fresh();
        });
    }

    /** One payment voucher for the net salaries: Dr salaries payable, Cr the bank or cash. */
    public function pay(PayrollRun $run, array $data, User $user): PayrollRun
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        $voucher = DB::transaction(function () use ($run, $data, $user) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $run->needsPayment()) {
                throw new AccountingException(__('This payroll is not approved or is already paid.'));
            }
            $payable = $run->company->systemAccount('salaries_payable') ?? throw new AccountingException(__('The chart of accounts has no account for :a. Bind it in the chart of accounts.', ['a' => Account::SYSTEM_KEYS['salaries_payable']]));
            $v = $this->pro->draftVoucher($run->company_id, $run->branch_id ?? $this->pro->branchId($run->company_id, null), 'payment', $payable->id, null, $run->net, $data, $user,
                __('Salaries'), __('Salaries of :m', ['m' => $run->period_label]).($run->branch ? ' — '.$run->branch->name : ''));
            $run->forceFill(['voucher_id' => $v->id])->save();
            AuditLog::record('paid', $run, null, ['voucher' => $v->id]);

            return $v;
        });
        $this->pro->maybePost($voucher, $data, $user);

        return $run->fresh();
    }
}
