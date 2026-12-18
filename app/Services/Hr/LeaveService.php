<?php

namespace App\Services\Hr;

use App\Exceptions\AccountingException;
use App\Models\AuditLog;
use App\Models\EmployeeLeave;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Services\Pro\ProService;
use App\Support\Perm;
use Illuminate\Support\Facades\DB;

/** Approving and cancelling leaves, and paying the air ticket that goes with a leave (Dr leave salary and tickets 6116). */
class LeaveService
{
    public function __construct(private PostingService $posting, private ProService $pro) {}

    public function approve(EmployeeLeave $leave, User $user): EmployeeLeave
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);

        return DB::transaction(function () use ($leave, $user) {
            $leave = EmployeeLeave::whereKey($leave->id)->lockForUpdate()->firstOrFail();
            if ($leave->status !== 'requested') {
                throw new AccountingException(__('Only a requested leave can be approved.'));
            }
            $clash = EmployeeLeave::where('employee_id', $leave->employee_id)->approved()->whereKeyNot($leave->id)
                ->overlapping($leave->start_date->toDateString(), $leave->end_date->toDateString())->exists();
            if ($clash) {
                throw new AccountingException(__('The employee has another approved leave in these days.'));
            }
            if ($this->inApprovedPayroll($leave)) {
                throw new AccountingException(__('The payroll of this month is already approved. Cancel it first, or record the leave in a later month.'));
            }
            $leave->forceFill(['status' => 'approved', 'approved_by' => $user->id])->save();
            AuditLog::record('approved', $leave, ['status' => 'requested'], ['status' => 'approved']);

            return $leave;
        });
    }

    public function cancel(EmployeeLeave $leave, User $user, string $reason): EmployeeLeave
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);
        $leave = $leave->fresh();
        if ($leave->status === 'cancelled') {
            return $leave;
        }
        if ($leave->ticketIsPaid()) {
            throw new AccountingException(__('Cancel the ticket voucher :v first.', ['v' => $leave->ticketVoucher->display_number]));
        }
        if ($leave->status === 'approved' && $this->inApprovedPayroll($leave)) {
            throw new AccountingException(__('The payroll of this month is already approved. Cancel it first, or record the leave in a later month.'));
        }
        $before = $leave->status;
        $leave->update(['status' => 'cancelled']);
        AuditLog::record('cancelled', $leave, ['status' => $before], ['status' => 'cancelled'], $reason);

        return $leave;
    }

    /** Pay the air ticket of an approved leave: a payment voucher on leave salary and tickets (6116). */
    public function payTicket(EmployeeLeave $leave, array $data, User $user): EmployeeLeave
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);
        $voucher = DB::transaction(function () use ($leave, $data, $user) {
            $leave = EmployeeLeave::whereKey($leave->id)->lockForUpdate()->firstOrFail();
            if (! $leave->needsTicketPayment()) {
                throw new AccountingException(__('This leave has no ticket to pay, or it is already paid.'));
            }
            $account = $leave->company->systemAccount('leave_expense') ?? throw new AccountingException(__('The chart of accounts has no account for :a. Bind it in the chart of accounts.', ['a' => \App\Models\Account::SYSTEM_KEYS['leave_expense']]));
            $e = $leave->employee;
            $v = $this->pro->draftVoucher($leave->company_id, $this->pro->branchId($leave->company_id, $e->branch_id), 'payment', $account->id, null, $leave->ticket_amount, $data, $user,
                $data['payee'] ?? $e->name, __('Air ticket of :e', ['e' => $e->name]).' — '.$leave->typeLabel().' '.$leave->start_date->format('Y-m-d'));
            $leave->forceFill(['ticket_voucher_id' => $v->id])->save();
            AuditLog::record('paid', $leave, null, ['ticket_voucher' => $v->id]);

            return $v;
        });
        $this->pro->maybePost($voucher, $data, $user);

        return $leave->fresh();
    }

    private function inApprovedPayroll(EmployeeLeave $leave): bool
    {
        return \App\Models\PayrollLine::where('employee_id', $leave->employee_id)
            ->whereHas('run', fn ($q) => $q->where('status', 'approved')->where(fn ($q) => $q
                ->whereRaw('(year * 100 + month) between ? and ?', [(int) $leave->start_date->format('Ym'), (int) $leave->end_date->format('Ym')])))
            ->exists();
    }
}
