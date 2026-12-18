<?php

namespace App\Models;

use App\Support\Expiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A document or contract of the company (licenses, leases, agreements, policies) with its start and end and a reminder before it ends. */
class CompanyDocument extends Model
{
    public const KINDS = [
        'trade_license' => 'Trade license',
        'establishment_card' => 'Establishment card',
        'lease' => 'Lease contract',
        'permit' => 'Permit or certificate',
        'membership' => 'Chamber membership',
        'insurance' => 'Insurance policy',
        'contract' => 'Contract or agreement',
        'other' => 'Other document',
    ];

    public const STATUSES = ['active' => 'Active', 'archived' => 'Archived'];

    protected $guarded = ['id'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'files' => 'array', 'value' => 'decimal:2', 'remind_days' => 'integer'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }

    /** Active documents ending within their own reminder period, or already ended. */
    public function scopeNeedingRenewal(Builder $q): Builder
    {
        return $q->where('status', 'active')->whereNotNull('end_date')
            ->whereRaw('end_date <= DATE_ADD(?, INTERVAL remind_days DAY)', [now()->toDateString()]);
    }

    public function status(): ?string
    {
        if (! $this->end_date) {
            return null;
        }
        $today = now()->startOfDay();

        return match (true) {
            $this->end_date->lt($today) => 'expired',
            $this->end_date->lte($today->copy()->addDays($this->remind_days)) => 'expiring',
            default => 'valid',
        };
    }

    public function color(): string
    {
        return match ($this->status()) { 'expired' => 'danger', 'expiring' => 'warning', 'valid' => 'success', default => 'gray' };
    }

    public function kindLabel(): string
    {
        return __(self::KINDS[$this->kind] ?? $this->kind);
    }

    public function describe(): ?string
    {
        return Expiry::describe($this->end_date);
    }
}
