<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An advance (loan) to an employee: paid by a payment voucher on the employee's account, repaid by receipts or, later, salary deductions. */
class EmployeeAdvance extends Model
{
    public const STATUSES = ['unpaid' => 'Not paid yet', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'first_deduction' => 'date', 'amount' => 'decimal:2', 'installments' => 'integer'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function voucher(): BelongsTo { return $this->belongsTo(Voucher::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    public function voucherIsLive(): bool
    {
        return $this->voucher_id && $this->voucher && $this->voucher->status !== 'cancelled';
    }

    public function needsPayment(): bool
    {
        return $this->status === 'unpaid' || ($this->status === 'paid' && ! $this->voucherIsLive());
    }

    /** Monthly deduction (AED), the last one takes the rounding. */
    public function installmentAmount(): float
    {
        return round((float) $this->amount / max(1, $this->installments), 2);
    }
}
