<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** End-of-service settlement: gratuity + leave pay + dues − what the employee owes; approved into an entry, paid by a voucher. */
class EmployeeSettlement extends Model
{
    public const REASONS = ['resignation' => 'Resignation', 'termination' => 'Termination by the employer', 'contract_end' => 'End of contract', 'other' => 'Other'];

    public const STATUSES = ['draft' => 'Draft', 'approved' => 'Approved', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['last_day' => 'date', 'service_years' => 'decimal:3', 'basic_salary' => 'decimal:2', 'gratuity' => 'decimal:2', 'leave_days' => 'decimal:2',
        'leave_pay' => 'decimal:2', 'salary_due' => 'decimal:2', 'other_dues' => 'decimal:2', 'deductions' => 'decimal:2', 'net' => 'decimal:2'];

    protected static function booted(): void
    {
        static::saving(function (EmployeeSettlement $s) {
            $c = fn ($f) => Money::toCents((string) ($s->{$f} ?? 0));
            $s->net = Money::fromCents($c('gratuity') + $c('leave_pay') + $c('salary_due') + $c('other_dues') - $c('deductions'));
        });
    }

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function journalEntry(): BelongsTo { return $this->belongsTo(JournalEntry::class); }
    public function voucher(): BelongsTo { return $this->belongsTo(Voucher::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    public function voucherIsLive(): bool
    {
        return $this->voucher_id && $this->voucher && $this->voucher->status !== 'cancelled';
    }

    public function needsPayment(): bool
    {
        return $this->status === 'approved' && (float) $this->net > 0 && ! $this->voucherIsLive();
    }
}
