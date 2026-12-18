<?php

namespace App\Models;

use App\Models\Concerns\HasExpiringDocuments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A company vehicle: registration and insurance renewals, its driver, its fines and fees. */
class Vehicle extends Model
{
    use HasExpiringDocuments;

    public const STATUSES = ['active' => 'In service', 'inactive' => 'Out of service'];

    public const DOCUMENTS = [
        'registration' => ['Registration (mulkiya)', 'registration_no', 'registration_expiry'],
        'insurance' => ['Vehicle insurance', 'insurance_policy_no', 'insurance_expiry'],
    ];

    protected $guarded = ['id'];

    protected $casts = ['registration_expiry' => 'date', 'insurance_expiry' => 'date', 'files' => 'array', 'year' => 'integer'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function driver(): BelongsTo { return $this->belongsTo(Employee::class, 'driver_id'); }
    public function asset(): BelongsTo { return $this->belongsTo(Asset::class); }
    public function charges(): HasMany { return $this->hasMany(ProCharge::class); }

    /** "أبو ظبي 5 12345" */
    public function getPlateAttribute(): string
    {
        return trim(__(Branch::EMIRATES[$this->plate_emirate] ?? (string) $this->plate_emirate).' '.$this->plate_code.' '.$this->plate_no);
    }

    public function getLabelAttribute(): string
    {
        $what = trim($this->make.' '.$this->model);

        return $this->plate.($what !== '' ? ' · '.$what : '');
    }
}
