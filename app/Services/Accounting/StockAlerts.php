<?php

namespace App\Services\Accounting;

use App\Models\Company;
use App\Models\Item;
use App\Models\StockDocument;
use App\Models\StockLevel;
use App\Models\StockLot;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Lots and expiry, processing loss per lot, and items below their minimum level. Quantities in milli-units. */
class StockAlerts
{
    /**
     * Lots with stock, one row per lot and warehouse, earliest expiry first.
     * $state: all | alert (expired or within the alert days) | expired | near.
     *
     * @return Collection<int, array>
     */
    public function lots(Company $company, ?string $asOf = null, ?int $warehouseId = null, string $state = 'all', ?int $itemId = null): Collection
    {
        $asOf ??= now()->toDateString();
        $balances = DB::table('stock_moves')->where('company_id', $company->id)->whereNotNull('lot_id')->where('date', '<=', $asOf)
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))->when($itemId, fn ($q) => $q->where('item_id', $itemId))
            ->groupBy('lot_id', 'warehouse_id')->selectRaw('lot_id, warehouse_id, SUM(quantity) qty')->havingRaw('SUM(quantity) > 0')->get();
        if ($balances->isEmpty()) {
            return collect();
        }
        $lots = StockLot::with(['item', 'party'])->whereIn('id', $balances->pluck('lot_id')->unique())->get()->keyBy('id');
        $warehouses = Warehouse::whereIn('id', $balances->pluck('warehouse_id')->unique())->get()->keyBy('id');
        $flow = $this->lotFlow($lots->keys()->all(), $asOf);

        return $balances->map(function ($b) use ($lots, $warehouses, $asOf, $flow) {
            $lot = $lots[$b->lot_id];
            $received = $flow[$lot->id]['received'] ?? 0;
            $loss = $flow[$lot->id]['loss'] ?? 0;

            return [
                'lot' => $lot, 'item' => $lot->item, 'warehouse' => $warehouses[$b->warehouse_id] ?? null,
                'qty' => InventoryService::milli((string) $b->qty),
                'received' => $received, 'loss' => $loss, 'loss_pct' => $received > 0 ? round($loss * 100 / $received, 2) : null,
                'days_left' => $lot->daysLeft($asOf), 'state' => $lot->expiryState($asOf),
            ];
        })->filter(fn ($r) => match ($state) {
            'alert' => in_array($r['state'], ['expired', 'near'], true),
            'expired', 'near' => $r['state'] === $state,
            default => true,
        })->sortBy(fn ($r) => [$r['lot']->expiry_date?->format('Y-m-d') ?? '9999-12-31', $r['item']->code, $r['lot']->lot_no])->values();
    }

    /**
     * Per lot: quantity received (stock-in other than transfers between warehouses and reversals)
     * and quantity lost in processing.
     *
     * @return array<int, array{received: int, loss: int}>
     */
    public function lotFlow(array $lotIds, ?string $asOf = null): array
    {
        $doc = (new StockDocument)->getMorphClass();
        $rows = DB::table('stock_moves as m')->leftJoin('stock_documents as d', function ($j) use ($doc) {
            $j->on('d.id', '=', 'm.source_id')->where('m.source_type', '=', $doc);
        })->whereIn('m.lot_id', $lotIds)->when($asOf, fn ($q) => $q->where('m.date', '<=', $asOf))
            ->selectRaw('m.lot_id, m.quantity, d.type doc_type')->get();
        $out = [];
        foreach ($rows as $r) {
            $q = InventoryService::milli((string) $r->quantity);
            $out[$r->lot_id] ??= ['received' => 0, 'loss' => 0];
            if ($q > 0 && $r->doc_type !== 'transfer') {
                $out[$r->lot_id]['received'] += $q;
            }
            if ($r->doc_type === 'processing') {
                $out[$r->lot_id]['loss'] -= $q;
            }
        }

        return $out;
    }

    /** Count of lots expired or about to expire, for the dashboard. */
    public function alertCount(Company $company): int
    {
        return $this->lots($company, state: 'alert')->count();
    }

    /**
     * Items at or below their minimum level, per warehouse (or all warehouses together for a company-wide level),
     * with the quantity to order: up to the maximum level, or twice the minimum when no maximum is set,
     * rounded up to whole purchase units.
     *
     * @return Collection<int, array>
     */
    public function shortages(Company $company, ?int $warehouseId = null, bool $all = false): Collection
    {
        $levels = StockLevel::with(['item.units', 'warehouse'])->where('company_id', $company->id)
            ->when($warehouseId, fn ($q) => $q->where(fn ($q) => $q->where('warehouse_id', $warehouseId)->orWhereNull('warehouse_id')))
            ->get()->filter(fn ($l) => $l->item?->isStock() && $l->item->is_active);

        return $levels->map(function (StockLevel $l) {
            $item = $l->item;
            $onHand = InventoryService::milli($l->warehouse_id ? $item->qtyIn($l->warehouse_id) : (string) $item->qty_on_hand);
            $min = InventoryService::milli($l->min_qty);
            $max = $l->max_qty !== null ? InventoryService::milli($l->max_qty) : 2 * $min;
            $need = max(0, max($max, $min) - $onHand);
            $unit = $item->defaultUnit(false);
            $factor = InventoryService::milli($item->factorOf($unit)) ?: 1000;
            $units = $need > 0 ? (int) ceil($need / $factor) : 0;
            $last = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
                ->where('l.item_id', $item->id)->where('i.kind', 'purchase')->where('i.status', 'posted')
                ->orderByDesc('i.date')->orderByDesc('i.id')->select('i.party_id', 'l.unit_price', 'l.unit')->first();

            return [
                'level' => $l, 'item' => $item, 'warehouse' => $l->warehouse,
                'on_hand' => $onHand, 'min' => $min, 'max' => $l->max_qty !== null ? $max : null,
                'short' => $onHand <= $min, 'shortage' => max(0, $min - $onHand),
                'order_units' => $units, 'order_unit' => $unit, 'order_base' => $units * $factor,
                'last_party_id' => $last?->party_id, 'last_price' => $last ? (float) $last->unit_price : null, 'last_unit' => $last?->unit,
            ];
        })->filter(fn ($r) => $all || $r['short'])
            ->sortBy(fn ($r) => [$r['item']->code, $r['warehouse']?->code ?? ''])->values();
    }

    public function shortageCount(Company $company): int
    {
        return $this->shortages($company)->count();
    }

    /** Lots offered for an item in a warehouse: earliest expiry first, with quantity and expiry. */
    public static function lotOptions(?Item $item, ?int $warehouseId, bool $withEmpty = false): array
    {
        if (! $item?->tracksLots()) {
            return [];
        }
        $out = [];
        foreach (app(InventoryService::class)->lotBalances($item, $warehouseId) as $r) {
            $out[$r->lot_id] = $r->lot_no.' · '.number_format((float) $r->qty, 3).' '.$item->unit
                .($r->expiry_date ? ' · '.__('Exp.').' '.Carbon::parse($r->expiry_date)->format('Y-m-d') : '');
        }

        return $out;
    }
}
