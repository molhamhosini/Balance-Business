<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Minimum (reorder point) and maximum (order up to) stock of an item, per warehouse or for all warehouses. */
class StockLevel extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['min_qty' => 'decimal:3', 'max_qty' => 'decimal:3'];

    public function item(): BelongsTo { return $this->belongsTo(Item::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
}
