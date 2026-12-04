<?php

namespace App\Models;

use App\Exceptions\AccountingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_price' => 'decimal:4', 'net' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2', 'cost' => 'decimal:2', 'unit_factor' => 'decimal:6', 'production_date' => 'date', 'expiry_date' => 'date'];

    protected static function booted(): void
    {
        $guard = function (InvoiceLine $l) {
            $inv = Invoice::find($l->invoice_id);
            if ($inv && ! Invoice::$amending && $inv->status !== 'draft' && ! ($inv->isQuotation() && $inv->status === 'sent')) {
                throw new AccountingException(__('Lines of a posted invoice cannot be changed.'));
            }
        };
        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }
    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
    public function taxCode(): BelongsTo { return $this->belongsTo(TaxCode::class); }
    public function item(): BelongsTo { return $this->belongsTo(Item::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function lot(): BelongsTo { return $this->belongsTo(StockLot::class); }
    public function costCenter(): BelongsTo { return $this->belongsTo(CostCenter::class); }

    /** Lot of the first stock move written for this line (where a sale took its stock from). */
    public function moveLotId(): ?int
    {
        return StockMove::where('source_type', (new Invoice)->getMorphClass())->where('source_id', $this->invoice_id)
            ->where('item_id', $this->item_id)->whereNotNull('lot_id')->orderBy('id')->value('lot_id');
    }
}
