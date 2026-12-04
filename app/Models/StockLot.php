<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** A lot / batch of an item: its own number, production (or receipt) date, expiry date and supplier. */
class StockLot extends Model
{
    public const DEFAULT_ALERT_DAYS = 7;

    protected $guarded = ['id'];

    protected $casts = ['production_date' => 'date', 'expiry_date' => 'date'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function item(): BelongsTo { return $this->belongsTo(Item::class); }
    public function party(): BelongsTo { return $this->belongsTo(Party::class); }
    public function moves(): HasMany { return $this->hasMany(StockMove::class, 'lot_id'); }

    /** Quantity of this lot (base units), in one warehouse or all. */
    public function qtyIn(?int $warehouseId = null): string
    {
        return (string) $this->moves()->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))->sum('quantity');
    }

    /** Days left until expiry (negative once expired), or null without an expiry date. */
    public function daysLeft(?string $asOf = null): ?int
    {
        return $this->expiry_date ? (int) Carbon::parse($asOf ?? now()->toDateString())->startOfDay()->diffInDays($this->expiry_date->copy()->startOfDay(), false) : null;
    }

    public function alertDays(): int { return (int) ($this->item?->expiry_alert_days ?? self::DEFAULT_ALERT_DAYS); }

    /** expired | near | ok | none */
    public function expiryState(?string $asOf = null): string
    {
        $d = $this->daysLeft($asOf);

        return match (true) {
            $d === null => 'none',
            $d < 0 => 'expired',
            $d <= $this->alertDays() => 'near',
            default => 'ok',
        };
    }

    public function getLabelAttribute(): string
    {
        return $this->lot_no.($this->expiry_date ? ' · '.__('Exp.').' '.$this->expiry_date->format('Y-m-d') : '');
    }
}
