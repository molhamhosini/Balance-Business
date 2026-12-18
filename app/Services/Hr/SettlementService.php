<?php

namespace App\Services\Hr;

use App\Exceptions\AccountingException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeSettlement;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Services\Pro\ProService;
use App\Support\Money;
use App\Support\Perm;
use Illuminate\Support\Facades\DB;

/**
 * Final settlement when an employee leaves.
 *  approve: posts EOS-YYYY-#####: Dr gratuity provision (2123) for the gratuity, Dr leave salary (6116) for the unused
 *           leave, Dr basic salaries / allowances for salary still due and other dues; Cr the employee's account for
 *           what they owe, Cr salaries payable (2122) for the net. The employee is marked as left.
 *  pay:     a payment voucher Dr salaries payable, Cr the bank or cash.
 */
class SettlementService
{
    public function __construct(private PostingService $posting, private ProService $pro) {}

    /** Figures proposed for a settlement on $lastDay (all editable before approval). */
    public function propose(Employee $e, string $lastDay): array
    {
        $e = $e->fresh();
        $g = Entitlements::gratuity($e, $lastDay);
        $l = Entitlements::leave($e, $lastDay);
        $owed = max(0, $e->balanceCents());

        return [
            'service_years' => $g['years'], 'basic_salary' => $e->basic_salary,
            'gratuity' => Money::fromCents($g['amount']), 'leave_days' => max(0, $l['balance']), 'leave_pay' => Money::fromCents($l['value']),
            'deductions' => Money::fromCents($owed),
        ];
    }

    public function create(Employee $e, array $data, User $user): EmployeeSettlement
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        if (EmployeeSettlement::where('employee_id', $e->id)->where('status', '!=', 'cancelled')->exists()) {
            throw new AccountingException(__(':e already has a final settlement.', ['e' => $e->name]));
        }
        $s = EmployeeSettlement::create(array_intersect_key($data, array_flip(['last_day', 'reason', 'service_years', 'basic_salary', 'gratuity', 'leave_days', 'leave_pay', 'salary_due', 'other_dues', 'deductions', 'notes']))
            + $this->propose($e, $data['last_day']) + ['company_id' => $e->company_id, 'employee_id' => $e->id, 'status' => 'draft', 'created_by' => $user->id]);
        AuditLog::record('created', $s, null, $s->toArray());

        return $s;
    }

    public function approve(EmployeeSettlement $s, User $user): EmployeeSettlement
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);

        return DB::transaction(function () use ($s, $user) {
            $s = EmployeeSettlement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'draft') {
                throw new AccountingException(__('Only a draft settlement can be approved.'));
            }
            if (Money::toCents((string) $s->net) < 0) {
                throw new AccountingException(__('The deductions are more than the dues. Lower the deductions and collect the rest by a receipt voucher.'));
            }
            $e = $s->employee;
            $company = $s->company;
            $acc = fn (string $key) => $company->systemAccount($key)
                ?? throw new AccountingException(__('The chart of accounts has no account for :a. Bind it in the chart of accounts.', ['a' => Account::SYSTEM_KEYS[$key] ?? $key]));
            $desc = __('Final settlement of :e', ['e' => $e->name]);
            $c = fn (string $f) => Money::toCents((string) $s->{$f});
            $lines = array_values(array_filter([
                $c('gratuity') > 0 ? ['account_id' => $acc('gratuity_payable')->id, 'debit' => Money::fromCents($c('gratuity')), 'credit' => 0, 'description' => $desc.' — '.__('End-of-service gratuity')] : null,
                $c('leave_pay') > 0 ? ['account_id' => $acc('leave_expense')->id, 'debit' => Money::fromCents($c('leave_pay')), 'credit' => 0, 'description' => $desc.' — '.__('Unused leave')] : null,
                $c('salary_due') > 0 ? ['account_id' => $acc('basic_salaries')->id, 'debit' => Money::fromCents($c('salary_due')), 'credit' => 0, 'description' => $desc.' — '.__('Salary due')] : null,
                $c('other_dues') > 0 ? ['account_id' => $acc('allowances')->id, 'debit' => Money::fromCents($c('other_dues')), 'credit' => 0, 'description' => $desc.' — '.__('Other dues')] : null,
            ]));
            if (! $lines) {
                throw new AccountingException(__('The settlement has no dues.'));
            }
            if ($c('deductions') > 0) {
                $party = $this->pro->employeeParty($e);
                $lines[] = ['account_id' => $party->account_id, 'party_id' => $party->id, 'debit' => 0, 'credit' => Money::fromCents($c('deductions')), 'description' => $desc.' — '.__('Recovered from the employee account')];
            }
            if ($c('net') > 0) {
                $lines[] = ['account_id' => $acc('salaries_payable')->id, 'debit' => 0, 'credit' => Money::fromCents($c('net')), 'description' => $desc];
            }
            $entry = $this->posting->postGenerated($s, 'settlement', 'EOS', ['company_id' => $company->id, 'branch_id' => $this->pro->branchId($company->id, $e->branch_id),
                'date' => $s->last_day->toDateString(), 'description' => $desc], $lines, $user);
            $s->forceFill(['status' => 'approved', 'journal_entry_id' => $entry->id, 'approved_by' => $user->id])->save();
            $e->forceFill(['status' => 'left', 'left_date' => $s->last_day])->save();
            AuditLog::record('approved', $s, ['status' => 'draft'], ['status' => 'approved', 'entry' => $entry->number, 'net' => $s->net]);

            return $s;
        });
    }

    public function cancel(EmployeeSettlement $s, User $user, string $reason): EmployeeSettlement
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);

        return DB::transaction(function () use ($s, $user, $reason) {
            $s = EmployeeSettlement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status === 'cancelled') {
                return $s;
            }
            if ($s->voucherIsLive()) {
                throw new AccountingException(__('Cancel the payment voucher :v first.', ['v' => $s->voucher->display_number]));
            }
            if ($s->status === 'approved' && $s->journalEntry?->status === 'posted') {
                $this->posting->reverse($s->journalEntry, $user, $reason, system: true);
                $s->employee->forceFill(['status' => 'active', 'left_date' => null])->save();
            }
            $before = $s->status;
            $s->forceFill(['status' => 'cancelled'])->save();
            AuditLog::record('cancelled', $s, ['status' => $before], ['status' => 'cancelled'], $reason);

            return $s->fresh();
        });
    }

    public function pay(EmployeeSettlement $s, array $data, User $user): EmployeeSettlement
    {
        $this->posting->authorize($user, Perm::PAYROLL_MANAGE);
        $voucher = DB::transaction(function () use ($s, $data, $user) {
            $s = EmployeeSettlement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if (! $s->needsPayment()) {
                throw new AccountingException(__('This settlement is not approved or is already paid.'));
            }
            $payable = $s->company->systemAccount('salaries_payable') ?? throw new AccountingException(__('The chart of accounts has no account for :a. Bind it in the chart of accounts.', ['a' => Account::SYSTEM_KEYS['salaries_payable']]));
            $e = $s->employee;
            $v = $this->pro->draftVoucher($s->company_id, $this->pro->branchId($s->company_id, $e->branch_id), 'payment', $payable->id, null, $s->net, $data, $user,
                $e->name, __('Final settlement of :e', ['e' => $e->name]));
            $s->forceFill(['voucher_id' => $v->id])->save();
            AuditLog::record('paid', $s, null, ['voucher' => $v->id]);

            return $v;
        });
        $this->pro->maybePost($voucher, $data, $user);

        return $s->fresh();
    }
}
