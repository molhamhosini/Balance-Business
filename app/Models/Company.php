<?php

namespace App\Models;

use Filament\Models\Contracts\HasCurrentTenantLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model implements HasCurrentTenantLabel
{
    protected $guarded = ['id'];

    protected $casts = [
        'segregation_of_duties' => 'boolean',
        'allow_negative_cash' => 'boolean', 'allow_negative_stock' => 'boolean',
        'voucher_approval_limit' => 'decimal:2',
    ];

    public function getCurrentTenantLabel(): string
    {
        return __('Current company');
    }

    public function getNameAttribute(): string
    {
        return app()->getLocale() === 'en' && $this->name_en ? $this->name_en : $this->name_ar;
    }

    public function users(): BelongsToMany { return $this->belongsToMany(User::class); }
    public function branches(): HasMany { return $this->hasMany(Branch::class); }
    public function accounts(): HasMany { return $this->hasMany(Account::class); }
    public function fiscalYears(): HasMany { return $this->hasMany(FiscalYear::class); }

    /** The year the program works in: the open year containing today, else the latest open year, else the latest year. */
    public function currentFiscalYear(): ?FiscalYear
    {
        $today = now()->toDateString();
        $open = $this->fiscalYears()->where('status', 'open');

        return (clone $open)->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->first()
            ?? (clone $open)->orderByDesc('start_date')->first()
            ?? $this->fiscalYears()->orderByDesc('start_date')->first();
    }
    public function fiscalPeriods(): HasMany { return $this->hasMany(FiscalPeriod::class); }
    public function taxCodes(): HasMany { return $this->hasMany(TaxCode::class); }
    public function journalEntries(): HasMany { return $this->hasMany(JournalEntry::class); }
    public function vouchers(): HasMany { return $this->hasMany(Voucher::class); }
    public function parties(): HasMany { return $this->hasMany(Party::class); }
    public function invoices(): HasMany { return $this->hasMany(Invoice::class); }
    public function warehouses(): HasMany { return $this->hasMany(Warehouse::class); }
    public function items(): HasMany { return $this->hasMany(Item::class); }
    public function costCenters(): HasMany { return $this->hasMany(CostCenter::class); }
    public function assets(): HasMany { return $this->hasMany(Asset::class); }
    public function assetCategories(): HasMany { return $this->hasMany(AssetCategory::class); }
    public function userNotes(): HasMany { return $this->hasMany(UserNote::class); }
    public function exchangeRates(): HasMany { return $this->hasMany(ExchangeRate::class); }
    public function transfers(): HasMany { return $this->hasMany(Transfer::class); }
    public function bankStatements(): HasMany { return $this->hasMany(BankStatement::class); }
    public function stockDocuments(): HasMany { return $this->hasMany(StockDocument::class); }
    public function depreciationRuns(): HasMany { return $this->hasMany(DepreciationRun::class); }
    public function auditLogs(): HasMany { return $this->hasMany(AuditLog::class); }
    public function employees(): HasMany { return $this->hasMany(Employee::class); }
    public function vehicles(): HasMany { return $this->hasMany(Vehicle::class); }
    public function proCharges(): HasMany { return $this->hasMany(ProCharge::class); }
    public function employeeAdvances(): HasMany { return $this->hasMany(EmployeeAdvance::class); }
    public function companyDocuments(): HasMany { return $this->hasMany(CompanyDocument::class); }
    public function employeeLeaves(): HasMany { return $this->hasMany(EmployeeLeave::class); }
    public function payrollRuns(): HasMany { return $this->hasMany(PayrollRun::class); }
    public function employeeSettlements(): HasMany { return $this->hasMany(EmployeeSettlement::class); }

    public const INVENTORY_SYSTEMS = ['perpetual' => 'جرد مستمر', 'periodic' => 'جرد دوري'];

    /** Periodic inventory: purchases go to the purchases account, no cost-of-sales entry per sale; the
     *  inventory account is set to the stock value by a closing adjustment at the end of each period. */
    public function isPeriodic(): bool
    {
        return $this->inventory_system === 'periodic';
    }

    public function systemAccount(string $key): ?Account
    {
        return $this->accounts()->where('system_key', $key)->first();
    }
}
