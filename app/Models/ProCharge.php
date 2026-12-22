<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fine or government fee (government relations). Paying it drafts (or posts) a payment voucher:
 * Dr expense of its kind, or Dr employee receivables when charged to the employee; Cr cash / bank.
 */
class ProCharge extends Model
{
    /** kind => [label, default expense account code, is a fine] */
    public const KINDS = [
        'traffic_fine' => ['Traffic fine', '6640', true],
        'parking' => ['Parking fine', '6640', true],
        'other_fine' => ['Other fine', '6640', true],
        'tolls' => ['Road tolls (Salik / Darb)', '6490', false],
        'vehicle_registration' => ['Vehicle registration renewal', '6420', false],
        'vehicle_insurance' => ['Vehicle insurance', '6450', false],
        'residency' => ['Residency and visa', '6113', false],
        'emirates_id' => ['Emirates ID', '6113', false],
        'work_permit' => ['Work permit and labor contract', '6113', false],
        'health_insurance' => ['Health insurance', '6114', false],
        'marketing' => ['Marketing fees', '6310', false],
        'software' => ['Apps and websites services', '6240', false],
        'phone_bills' => ['Company phone bills', '6230', false],
        'other_fee' => ['Other government fee', '6420', false],
    ];

    public const STATUSES = ['unpaid' => 'Unpaid', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];

    public const CHARGED_TO = ['company' => 'The company', 'employee' => 'The employee'];

    /** Suggestions for the issuing authority (free text). */
    public const AUTHORITIES = ['Abu Dhabi Police', 'Dubai Police', 'Sharjah Police', 'RTA Dubai', 'Abu Dhabi Mobility (ITC)', 'Salik', 'Darb', 'ICP', 'GDRFA Dubai', 'MOHRE', 'Municipality'];

    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'paid_on' => 'date', 'amount' => 'decimal:2', 'files' => 'array', 'black_points' => 'integer'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function vehicle(): BelongsTo { return $this->belongsTo(Vehicle::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function voucher(): BelongsTo { return $this->belongsTo(Voucher::class); }
    public function recoveryVoucher(): BelongsTo { return $this->belongsTo(Voucher::class, 'recovery_voucher_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    public function isFine(): bool
    {
        return (bool) (self::KINDS[$this->kind][2] ?? false);
    }

    public function kindLabel(): string
    {
        return __(self::KINDS[$this->kind][0] ?? $this->kind);
    }

    /** The payment voucher still stands (draft or posted; not cancelled or deleted). */
    public function voucherIsLive(): bool
    {
        return $this->voucher_id && $this->voucher && $this->voucher->status !== 'cancelled';
    }

    /** Unpaid, or "paid" by a voucher that was later cancelled or deleted. */
    public function needsPayment(): bool
    {
        return $this->status === 'unpaid' || ($this->status === 'paid' && ! $this->voucherIsLive());
    }

    public function canRecover(): bool
    {
        return $this->charged_to === 'employee' && $this->status === 'paid' && $this->voucherIsLive()
            && ! ($this->recovery_voucher_id && $this->recoveryVoucher && $this->recoveryVoucher->status !== 'cancelled');
    }

    public function getTitleAttribute(): string
    {
        return trim($this->kindLabel().' '.($this->reference_no ? '#'.$this->reference_no : ''));
    }
}
