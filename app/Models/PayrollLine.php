<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One employee in a payroll: gross = basic + allowances + overtime + additions − absence; net = gross − deductions. */
class PayrollLine extends Model
{
    public const AMOUNTS = ['basic', 'allowances', 'overtime', 'additions', 'absence', 'advance_deduction', 'other_deduction'];

    protected $guarded = ['id'];

    protected $casts = ['basic' => 'decimal:2', 'allowances' => 'decimal:2', 'overtime' => 'decimal:2', 'additions' => 'decimal:2', 'absence' => 'decimal:2',
        'advance_deduction' => 'decimal:2', 'other_deduction' => 'decimal:2', 'gross' => 'decimal:2', 'net' => 'decimal:2', 'advance_allocations' => 'array',
        'days' => 'integer', 'leave_days' => 'integer'];

    protected static function booted(): void
    {
        static::saving(fn (PayrollLine $l) => $l->recompute());
    }

    public function run(): BelongsTo { return $this->belongsTo(PayrollRun::class, 'payroll_run_id'); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }

    public function cents(string $field): int
    {
        return Money::toCents((string) ($this->{$field} ?? 0));
    }

    public function recompute(): void
    {
        $gross = $this->cents('basic') + $this->cents('allowances') + $this->cents('overtime') + $this->cents('additions') - $this->cents('absence');
        $this->gross = Money::fromCents($gross);
        $this->net = Money::fromCents($gross - $this->cents('advance_deduction') - $this->cents('other_deduction'));
    }

    public function deductionsCents(): int
    {
        return $this->cents('advance_deduction') + $this->cents('other_deduction');
    }

    /** The basic salary actually earned (absence comes off the basic first), the rest is allowances. */
    public function basicEarnedCents(): int
    {
        return max(0, min($this->cents('gross'), $this->cents('basic') - $this->cents('absence')));
    }
}
