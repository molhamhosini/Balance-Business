<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Customer or supplier. Per the client's chart ("دفتر مساعد لكل عميل/مورد"), each party is a
 * sub-ledger on the control account (1131 customers, 2111 suppliers): journal lines carry party_id.
 */
class Party extends Model
{
    /** Employees are a sub-ledger too (each has its own account under 7000): fines charged to them, advances. */
    public const TYPES = ['customer' => 'عميل', 'supplier' => 'مورد', 'employee' => 'موظف'];

    protected $guarded = ['id'];

    /** A license expiring within this many days is flagged. */
    public const LICENSE_WARN_DAYS = 30;

    protected $casts = ['credit_limit' => 'decimal:2', 'is_related_party' => 'boolean', 'is_active' => 'boolean',
        'is_company' => 'boolean', 'has_branches' => 'boolean', 'license_issue_date' => 'date', 'license_expiry_date' => 'date'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
    public function taxCode(): BelongsTo { return $this->belongsTo(TaxCode::class); }
    public function invoices(): HasMany { return $this->hasMany(Invoice::class); }
    public function parent(): BelongsTo { return $this->belongsTo(self::class, 'parent_id'); }
    public function branches(): HasMany { return $this->hasMany(self::class, 'parent_id')->orderBy('code'); }

    /** This party plus its branches (a main account with branches holds the whole group). */
    public function familyIds(): array
    {
        return $this->has_branches ? [$this->id, ...$this->branches()->pluck('id')->all()] : [$this->id];
    }

    /** Next branch code under a main account: 1131-0002-01, 1131-0002-02 … */
    public static function nextBranchCode(self $parent): string
    {
        $prefix = $parent->code.'-';
        $last = static::where('parent_id', $parent->id)->lockForUpdate()->pluck('code')
            ->map(fn ($c) => str_starts_with($c, $prefix) ? (int) substr($c, strlen($prefix)) : 0)->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 2, '0', STR_PAD_LEFT);
    }

    /** null (not a company / no expiry date), valid, expiring (within LICENSE_WARN_DAYS) or expired. */
    public function licenseStatus(): ?string
    {
        if (! $this->is_company || ! $this->license_expiry_date) {
            return null;
        }
        $today = now()->startOfDay();

        return match (true) {
            $this->license_expiry_date->lt($today) => 'expired',
            $this->license_expiry_date->lte($today->copy()->addDays(self::LICENSE_WARN_DAYS)) => 'expiring',
            default => 'valid',
        };
    }

    /** Warning text for an expired or soon-expiring license, or null. */
    public function licenseWarning(): ?string
    {
        $date = $this->license_expiry_date?->format('Y-m-d');

        $text = match ($this->licenseStatus()) {
            'expired' => __('The trade license of :p expired on :d.', ['p' => $this->name, 'd' => $date]),
            'expiring' => __('The trade license of :p expires on :d (in :n days).', ['p' => $this->name, 'd' => $date, 'n' => (int) now()->startOfDay()->diffInDays($this->license_expiry_date)]),
            default => null,
        };

        // keep the date left-to-right inside Arabic text
        return $text === null ? null : preg_replace('/\d{4}-\d{2}-\d{2}/', "\u{202A}$0\u{202C}", $text);
    }

    /** Company parties whose license has expired or expires within LICENSE_WARN_DAYS. */
    public function scopeLicenseAlerts($q)
    {
        return $q->where('is_company', true)->whereNotNull('license_expiry_date')
            ->whereDate('license_expiry_date', '<=', now()->addDays(self::LICENSE_WARN_DAYS)->toDateString());
    }

    public function getNameAttribute(): string
    {
        return app()->getLocale() === 'en' && $this->name_en ? $this->name_en : $this->name_ar;
    }

    public function getLabelAttribute(): string
    {
        return $this->code.' — '.$this->name;
    }

    /** Sub-ledger balance in fils, debit positive (customers owe us > 0; we owe suppliers < 0). Includes branches. */
    public function balance(?string $asOf = null): int
    {
        $r = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('l.party_id', $this->familyIds())->whereIn('e.status', ['posted', 'reversed'])
            ->when($asOf, fn ($q) => $q->where('e.date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')->first();

        return Money::toCents((string) $r->d) - Money::toCents((string) $r->c);
    }

    /** Sequential code under the control account: 1131-0001, 1131-0002 … (suppliers 2111-0001 …). */
    public static function nextCode(int $companyId, string $type, string $controlCode): string
    {
        $prefix = $controlCode.'-';
        $last = static::where('company_id', $companyId)->where('type', $type)->where('code', 'like', $prefix.'%')
            ->whereNull('parent_id')->lockForUpdate()->pluck('code')->map(fn ($c) => (int) substr($c, strlen($prefix)))->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
