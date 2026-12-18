<?php

namespace App\Models;

use App\Models\Concerns\HasExpiringDocuments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An employee and the official documents the company renews for them (government relations). */
class Employee extends Model
{
    use HasExpiringDocuments;

    public const STATUSES = ['active' => 'On the job', 'left' => 'Left'];

    public const CONTRACT_TYPES = ['limited' => 'Limited term', 'unlimited' => 'Unlimited term'];

    /** key => [label, number column, expiry column] */
    public const DOCUMENTS = [
        'passport' => ['Passport', 'passport_no', 'passport_expiry'],
        'emirates_id' => ['Emirates ID', 'emirates_id_no', 'emirates_id_expiry'],
        'residency' => ['Residency', 'residency_no', 'residency_expiry'],
        'work_permit' => ['Work permit', 'work_permit_no', 'work_permit_expiry'],
        'contract' => ['Labor contract', 'contract_no', 'contract_end'],
        'insurance' => ['Health insurance', 'insurance_no', 'insurance_expiry'],
        'driving_license' => ['Driving license', 'driving_license_no', 'driving_license_expiry'],
    ];

    protected $guarded = ['id'];

    protected $casts = ['hire_date' => 'date', 'left_date' => 'date', 'passport_expiry' => 'date', 'emirates_id_expiry' => 'date', 'residency_expiry' => 'date',
        'work_permit_expiry' => 'date', 'contract_start' => 'date', 'contract_end' => 'date', 'insurance_expiry' => 'date', 'driving_license_expiry' => 'date', 'files' => 'array'];

    protected static function booted(): void
    {
        static::updated(function (Employee $e) {
            if ($e->party && $e->wasChanged(['name_ar', 'name_en', 'phone'])) { // the account keeps the employee's name
                $e->party->update(['name_ar' => $e->name_ar, 'name_en' => $e->name_en, 'phone' => $e->phone]);
            }
        });
        static::creating(function (Employee $e) {
            if (blank($e->code)) {
                $last = static::where('company_id', $e->company_id)->where('code', 'like', 'E-%')->lockForUpdate()->pluck('code')
                    ->map(fn ($c) => (int) substr($c, 2))->max() ?? 0;
                $e->code = 'E-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
            }
        });
    }

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function party(): BelongsTo { return $this->belongsTo(Party::class); }
    public function advances(): HasMany { return $this->hasMany(EmployeeAdvance::class); }
    public function vehicles(): HasMany { return $this->hasMany(Vehicle::class, 'driver_id'); }
    public function charges(): HasMany { return $this->hasMany(ProCharge::class); }

    public function getNameAttribute(): string
    {
        return app()->getLocale() === 'en' && filled($this->name_en) ? $this->name_en : $this->name_ar;
    }

    public function getLabelAttribute(): string
    {
        return $this->code.' · '.$this->name;
    }

    /** The employee's account (sub-ledger) was approved by an accountant. */
    public function hasAccount(): bool
    {
        return (bool) $this->party_id;
    }

    /** What the employee owes the company, from posted entries on their account (fils). */
    public function balanceCents(): int
    {
        return $this->party ? $this->party->balance() : 0;
    }
}
