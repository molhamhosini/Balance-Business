<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** A monthly payroll: draft lines per employee, approved into a journal entry (PAY-), paid by one payment voucher. */
class PayrollRun extends Model
{
    public const STATUSES = ['draft' => 'Draft', 'approved' => 'Approved', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['provision_gratuity' => 'boolean', 'approved_at' => 'datetime', 'gross' => 'decimal:2', 'deductions' => 'decimal:2', 'net' => 'decimal:2', 'gratuity_provision' => 'decimal:2'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function lines(): HasMany { return $this->hasMany(PayrollLine::class); }
    public function journalEntry(): BelongsTo { return $this->belongsTo(JournalEntry::class); }
    public function voucher(): BelongsTo { return $this->belongsTo(Voucher::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }

    public function periodStart(): Carbon
    {
        return Carbon::create($this->year, $this->month, 1)->startOfDay();
    }

    public function periodEnd(): Carbon
    {
        return $this->periodStart()->endOfMonth()->startOfDay();
    }

    /** "2026-12" */
    public function getPeriodAttribute(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    /** "نوفمبر 2026" / "November 2026" */
    public function getPeriodLabelAttribute(): string
    {
        return $this->periodStart()->locale(app()->getLocale())->translatedFormat('F Y');
    }

    public function getTitleAttribute(): string
    {
        return __('Payroll').' '.$this->period_label.($this->branch ? ' — '.$this->branch->name : '');
    }

    public function voucherIsLive(): bool
    {
        return $this->voucher_id && $this->voucher && $this->voucher->status !== 'cancelled';
    }

    public function needsPayment(): bool
    {
        return $this->status === 'approved' && (float) $this->net > 0 && ! $this->voucherIsLive();
    }
}
