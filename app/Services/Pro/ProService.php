<?php

namespace App\Services\Pro;

use App\Exceptions\AccountingException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\Party;
use App\Models\ProCharge;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\VoucherService;
use App\Support\Money;
use App\Support\Perm;
use Illuminate\Support\Facades\DB;

/**
 * Government relations money: fines and fees, employee advances and what employees pay back.
 * Each employee has an account in the chart of accounts (under 7000, code 7001 …) once an accountant
 * approves it. Vouchers are drafted for the accountants to post; a user who may post vouchers can post at once.
 */
class ProService
{
    /** Why the last "post now" did not post (closed period, cash would go negative…); the voucher stays a draft. */
    public ?string $postError = null;

    public function __construct(private VoucherService $vouchers, private PostingService $posting) {}

    public static function defaultExpenseAccountId(int $companyId, string $kind): ?int
    {
        $code = ProCharge::KINDS[$kind][1] ?? null;

        return $code ? Account::where('company_id', $companyId)->where('code', $code)->postable()->value('id') : null;
    }

    public static function defaultCashAccountId(int $companyId): ?int
    {
        $q = fn () => Account::where('company_id', $companyId)->postable();

        return $q()->where('code', '1112')->value('id') ?? $q()->where('is_cash', true)->orderBy('code')->value('id') ?? $q()->where('is_bank', true)->orderBy('code')->value('id');
    }

    /** An accountant approves the employee's account: a sub-account of 7000 «Employees current accounts» (7001, 7002 …) in the chart of accounts. */
    public function approveAccount(Employee $employee, User $user): Employee
    {
        $this->posting->authorize($user, Perm::ACCOUNTS_MANAGE);

        return DB::transaction(function () use ($employee) {
            $employee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($employee->party_id) {
                return $employee;
            }
            $account = static::createEmployeeAccount($employee);
            $party = Party::create([
                'company_id' => $employee->company_id, 'type' => 'employee', 'code' => $account->code,
                'name_ar' => $employee->name_ar, 'name_en' => $employee->name_en, 'phone' => $employee->phone, 'account_id' => $account->id,
                'country' => 'AE', 'payment_terms_days' => 0, 'notes' => __('Employee account').' '.$employee->code,
            ]);
            $employee->forceFill(['party_id' => $party->id])->saveQuietly();
            AuditLog::record('approved', $employee, null, ['account' => $account->code]);

            return $employee;
        });
    }

    /** The employee's own account under 7000, with the next free code (7001, 7002 …). */
    public static function createEmployeeAccount(Employee $employee): Account
    {
        $root = app(\App\Services\Accounting\CompanySetup::class)->employeeAccounts($employee->company);
        $base = (int) $root->code;
        $last = Account::where('company_id', $employee->company_id)->where('parent_id', $root->id)->lockForUpdate()->pluck('code')
            ->map(fn ($c) => (int) $c)->filter(fn ($c) => $c > $base && $c < $base + 1000)->max() ?? $base;
        $code = (string) ($last + 1);
        while (Account::where('company_id', $employee->company_id)->where('code', $code)->exists()) {
            $code = (string) ((int) $code + 1);
        }
        if ((int) $code >= $base + 1000) {
            throw new AccountingException(__('No free code is left under :c.', ['c' => $root->code]));
        }

        return Account::create([
            'company_id' => $employee->company_id, 'parent_id' => $root->id, 'code' => $code,
            'name_ar' => $employee->name_ar, 'name_en' => $employee->name_en,
            'class' => $root->class, 'nature' => 'both', 'statement' => 'balance_sheet', 'is_postable' => true, 'source' => 'system',
            'notes' => __('Employee account').' '.$employee->code,
        ]);
    }

    /**
     * Record the payment of a fine or fee: a payment voucher on its expense account, or on the employee's account when they bear it.
     * $data: paid_on, cash_account_id, payment_method, account_id (expense), post (bool)
     */
    public function pay(ProCharge $charge, array $data, User $user): ProCharge
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);

        $voucher = DB::transaction(function () use ($charge, $data, $user) {
            $charge = ProCharge::whereKey($charge->id)->lockForUpdate()->firstOrFail();
            if ($charge->status === 'cancelled') {
                throw new AccountingException(__('This charge is cancelled.'));
            }
            if (! $charge->needsPayment()) {
                throw new AccountingException(__('This charge is already paid.'));
            }
            $party = null;
            if ($charge->charged_to === 'employee') {
                $party = $this->employeeParty($charge->employee);
                $counter = $party->account_id;
            } else {
                $counter = (int) ($data['account_id'] ?? 0) ?: static::defaultExpenseAccountId($charge->company_id, $charge->kind);
                if (! $counter || ! Account::where('company_id', $charge->company_id)->whereKey($counter)->postable()->exists()) {
                    throw new AccountingException(__('Choose the expense account.'));
                }
            }
            $voucher = $this->draftVoucher($charge->company_id, $this->branchOf($charge), 'payment', $counter, $party, $charge->amount, $data, $user,
                $charge->authority ?: $charge->kindLabel(), $this->describe($charge));
            $charge->forceFill(['status' => 'paid', 'paid_on' => $voucher->date, 'voucher_id' => $voucher->id, 'recovery_voucher_id' => null])->save();
            AuditLog::record('paid', $charge, ['status' => 'unpaid'], ['status' => 'paid', 'voucher' => $voucher->id]);

            return $voucher;
        });
        $this->maybePost($voucher, $data, $user);

        return $charge->fresh();
    }

    /** The employee paid back a charge made on them: a receipt voucher on their account. */
    public function recover(ProCharge $charge, array $data, User $user): ProCharge
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);

        $voucher = DB::transaction(function () use ($charge, $data, $user) {
            $charge = ProCharge::whereKey($charge->id)->lockForUpdate()->firstOrFail();
            if (! $charge->canRecover()) {
                throw new AccountingException(__('Only a paid charge made on an employee can be recovered.'));
            }
            $party = $this->employeeParty($charge->employee);
            $voucher = $this->draftVoucher($charge->company_id, $this->branchOf($charge), 'receipt', $party->account_id, $party, $charge->amount, $data, $user,
                $charge->employee->name, __('Recovered from :e', ['e' => $charge->employee->name]).' — '.$this->describe($charge));
            $charge->forceFill(['recovery_voucher_id' => $voucher->id])->save();
            AuditLog::record('recovered', $charge, null, ['voucher' => $voucher->id]);

            return $voucher;
        });
        $this->maybePost($voucher, $data, $user);

        return $charge->fresh();
    }

    public function cancel(ProCharge|EmployeeAdvance $record, User $user, string $reason): ProCharge|EmployeeAdvance
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);
        $record = $record->fresh();
        if ($record->status !== 'unpaid') {
            throw new AccountingException(__('Only an unpaid record can be cancelled. Cancel its voucher instead.'));
        }
        $record->update(['status' => 'cancelled']);
        AuditLog::record('cancelled', $record, ['status' => 'unpaid'], ['status' => 'cancelled'], $reason);

        return $record;
    }

    /** Pay an advance to the employee: a payment voucher on their account. */
    public function payAdvance(EmployeeAdvance $advance, array $data, User $user): EmployeeAdvance
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);

        $voucher = DB::transaction(function () use ($advance, $data, $user) {
            $advance = EmployeeAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if ($advance->status === 'cancelled' || ! $advance->needsPayment()) {
                throw new AccountingException(__('This advance is already paid or cancelled.'));
            }
            $employee = $advance->employee;
            $party = $this->employeeParty($employee);
            $voucher = $this->draftVoucher($advance->company_id, $this->branchId($advance->company_id, $employee->branch_id), 'payment', $party->account_id, $party, $advance->amount, $data, $user,
                $employee->name, mb_substr(__('Advance to :e', ['e' => $employee->name]).($advance->reason ? ' — '.$advance->reason : '').' — '.__(':n installments', ['n' => $advance->installments]), 0, 255));
            $advance->forceFill(['status' => 'paid', 'voucher_id' => $voucher->id])->save();
            AuditLog::record('paid', $advance, ['status' => 'unpaid'], ['status' => 'paid', 'voucher' => $voucher->id]);

            return $voucher;
        });
        $this->maybePost($voucher, $data, $user);

        return $advance->fresh();
    }

    /** The employee pays back part of what they owe (an advance installment, a fine): a receipt voucher on their account. */
    public function receiveFromEmployee(Employee $employee, array $data, User $user): Voucher
    {
        $this->posting->authorize($user, Perm::PRO_MANAGE);
        $party = $this->employeeParty($employee);
        $voucher = DB::transaction(fn () => $this->draftVoucher($employee->company_id, $this->branchId($employee->company_id, $employee->branch_id), 'receipt', $party->account_id, $party,
            $data['amount'] ?? 0, $data, $user, $employee->name, mb_substr(__('Repayment from :e', ['e' => $employee->name]).(filled($data['description'] ?? null) ? ' — '.$data['description'] : ''), 0, 255)));
        $this->maybePost($voucher, $data, $user);

        return $voucher->fresh();
    }

    /** "Traffic fine #123 — أبو ظبي 5 12345 — Ahmad (Abu Dhabi Police)" */
    public function describe(ProCharge $c): string
    {
        $parts = [$c->title];
        if ($c->vehicle) {
            $parts[] = $c->vehicle->plate;
        }
        if ($c->employee) {
            $parts[] = $c->employee->name;
        }

        return mb_substr(implode(' — ', $parts).($c->authority ? ' ('.$c->authority.')' : ''), 0, 255);
    }

    public function employeeParty(?Employee $employee): Party
    {
        if (! $employee) {
            throw new AccountingException(__('Choose the employee.'));
        }
        if (! $employee->party) {
            throw new AccountingException(__('The account of :e awaits an accountant\'s approval.', ['e' => $employee->name]));
        }

        return $employee->party;
    }

    private function branchOf(ProCharge $c): int
    {
        return $this->branchId($c->company_id, $c->branch_id ?? $c->vehicle?->branch_id ?? $c->employee?->branch_id);
    }

    public function branchId(int $companyId, ?int $preferred): int
    {
        return $preferred ?? Branch::where('company_id', $companyId)->orderBy('id')->value('id');
    }

    public function draftVoucher(int $companyId, int $branchId, string $type, int $counterId, ?Party $party, $amount, array $data, User $user, ?string $partyName, string $description): Voucher
    {
        $cash = Account::where('company_id', $companyId)->whereKey($data['cash_account_id'] ?? 0)->postable()->first();
        if (! $cash || ! ($cash->is_cash || $cash->is_bank)) {
            throw new AccountingException(__('Choose a cash box or bank account.'));
        }
        $method = in_array($data['payment_method'] ?? 'cash', ['cash', 'bank_transfer', 'card'], true) ? ($data['payment_method'] ?? 'cash') : 'cash';
        if (Money::toCents((string) $amount) <= 0) {
            throw new AccountingException(__('Amount must be greater than zero.'));
        }
        $v = new Voucher([
            'company_id' => $companyId, 'branch_id' => $branchId, 'type' => $type,
            'date' => $data['paid_on'] ?? now()->toDateString(), 'cash_account_id' => $cash->id, 'counter_account_id' => $counterId,
            'party_id' => $party?->id, 'party_name' => $partyName,
            'amount' => $amount, 'payment_method' => $method, 'description' => mb_substr($description, 0, 255),
            'status' => 'draft', 'created_by' => $user->id,
        ]);
        $this->vouchers->computeTotals($v);
        $v->save();
        AuditLog::record('created', $v, null, $v->toArray(), __('From government relations'));

        return $v;
    }

    /** The payment stands either way: a voucher that cannot be posted now stays a draft for the accountants. */
    public function maybePost(Voucher $voucher, array $data, User $user): void
    {
        $this->postError = null;
        if (($data['post'] ?? false) && $user->can(Perm::VOUCHERS_POST)) {
            try {
                $this->vouchers->post($voucher, $user);
            } catch (AccountingException $e) {
                $this->postError = $e->getMessage();
            }
        }
    }
}
