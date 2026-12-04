<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Product / service card. Stock items are valued at weighted average cost, perpetually. */
class Item extends Model
{
    public const TYPES = ['stock' => 'صنف مخزني', 'service' => 'خدمة'];

    protected $guarded = ['id'];

    protected $casts = ['sale_price' => 'decimal:4', 'qty_on_hand' => 'decimal:3', 'avg_cost' => 'decimal:6', 'stock_value' => 'decimal:2', 'is_active' => 'boolean', 'track_lots' => 'boolean', 'validity_start_date' => 'date', 'validity_end_date' => 'date'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function units(): HasMany { return $this->hasMany(ItemUnit::class); }
    public function moves(): HasMany { return $this->hasMany(StockMove::class); }
    public function lots(): HasMany { return $this->hasMany(StockLot::class); }
    public function stockLevels(): HasMany { return $this->hasMany(StockLevel::class); }
    public function taxCode(): BelongsTo { return $this->belongsTo(TaxCode::class); }
    public function inventoryAccount(): BelongsTo { return $this->belongsTo(Account::class, 'inventory_account_id'); }
    public function cogsAccount(): BelongsTo { return $this->belongsTo(Account::class, 'cogs_account_id'); }
    public function salesAccount(): BelongsTo { return $this->belongsTo(Account::class, 'sales_account_id'); }
    public function purchaseAccount(): BelongsTo { return $this->belongsTo(Account::class, 'purchase_account_id'); }

    public function isStock(): bool { return $this->type === 'stock'; }

    /** E.g. "1 carton = 10 kg" between the purchase and the sale unit, or null when both are the base unit. */
    public function conversionText(): ?string
    {
        $pu = $this->defaultUnit(false);
        $su = $this->defaultUnit(true);
        if ($pu === $su && $pu === $this->unit) {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
        $ratio = (float) $this->factorOf($pu) / max(0.000001, (float) $this->factorOf($su));
        $out = '1 '.$pu.' = '.$n($ratio).' '.$su;
        if ($su !== $this->unit) {
            $out .= ' · 1 '.$su.' = '.$n((float) $this->factorOf($su)).' '.$this->unit;
        }

        return $out;
    }

    public function tracksLots(): bool { return $this->isStock() && $this->track_lots; }

    /** Cost per base unit with currency, e.g. "550.0000 AED/kg". */
    public function costLabel(float|string|null $aed = null): string
    {
        return \App\Support\CostLabel::perUnit($aed ?? $this->avg_cost, $this->unit, $this->company?->base_currency);
    }

    public function getNameAttribute(): string { return app()->getLocale() === 'en' && $this->name_en ? $this->name_en : $this->name_ar; }
    public function getLabelAttribute(): string { return $this->code.' — '.$this->name; }

    /** Quantity in a warehouse (base units) as of a date. */
    public function qtyIn(int $warehouseId, ?string $asOf = null): string
    {
        return (string) $this->moves()->where('warehouse_id', $warehouseId)->when($asOf, fn ($q) => $q->where('date', '<=', $asOf))->sum('quantity');
    }

    /** Factor of a unit name (base unit = 1). */
    public function factorOf(?string $unit): string
    {
        if (! $unit || $unit === $this->unit) {
            return '1';
        }

        return (string) ($this->units->firstWhere('name', $unit)?->factor ?? 1);
    }

    /** Unit proposed on a new sales or purchase line (falls back to the base unit). */
    public function defaultUnit(bool $sale): string
    {
        $u = $sale ? $this->sale_unit : $this->purchase_unit;

        return $u && ($u === $this->unit || $this->units->contains('name', $u)) ? $u : $this->unit;
    }

    /** Sale price of one unit: the unit's own price when set, else the base price × factor. */
    public function salePriceFor(string $unit): float
    {
        if ($unit === $this->unit) {
            return (float) $this->sale_price;
        }
        $u = $this->units->firstWhere('name', $unit);
        if ($u && (float) $u->sale_price) {
            return (float) $u->sale_price;
        }

        return round((float) $this->sale_price * (float) $this->factorOf($unit), 4);
    }

    public static function nextCode(int $companyId): string
    {
        $n = static::where('company_id', $companyId)->where('code', 'like', 'P%')->count() + 1;
        do {
            $code = 'P'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (static::where('company_id', $companyId)->where('code', $code)->exists());

        return $code;
    }

    public function valueCents(): int { return Money::toCents($this->stock_value); }
}
