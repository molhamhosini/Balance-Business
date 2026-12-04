<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\StockDocument;
use App\Models\StockLot;
use App\Models\StockMove;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Money;
use App\Support\Perm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Perpetual inventory at weighted average cost (one average per item for the company).
 * Every move updates quantity, value and the journal at once. Quantities are in base units
 * with 3 decimals (mil-units); values are fils. Back-dated moves take the average current at posting.
 */
class InventoryService
{
    public function __construct(private PostingService $posting, private SequenceService $sequences) {}

    public static function milli(string|int|float|null $qty): int
    {
        $v = trim(str_replace(',', '', (string) ($qty ?? '0')));
        $neg = str_starts_with($v, '-');
        [$i, $f] = array_pad(explode('.', ltrim($v, '+-'), 2), 2, '');
        $n = (int) ($i ?: '0') * 1000 + (int) str_pad(substr($f, 0, 3), 3, '0');

        return $neg ? -$n : $n;
    }

    public static function qty(int $milli): string
    {
        $s = $milli < 0 ? '-' : '';
        $m = abs($milli);

        return $s.intdiv($m, 1000).'.'.str_pad((string) ($m % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** Base quantity (milli) of qty × factor, half-up. */
    public static function baseMilli(string|float $qty, string|float $factor): int
    {
        $q = self::milli((string) $qty);
        $f = (int) round(((float) $factor) * 1000000); // factor with 6 decimals

        return intdiv(abs($q) * $f + 500000, 1000000) * ($q < 0 ? -1 : 1);
    }

    private function lockItem(Item $item): Item
    {
        $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
        if (! $item->isStock()) {
            throw new AccountingException(__(':i is a service, not a stock item.', ['i' => $item->label]));
        }

        return $item;
    }

    /** Stock in. $valueCents is the total cost of the quantity. */
    public function receive(Item $item, Warehouse $wh, int $milli, int $valueCents, string $date, ?Model $source = null, ?int $entryId = null, ?string $desc = null, ?int $lotId = null): StockMove
    {
        if ($milli <= 0) {
            throw new AccountingException(__('Quantity must be greater than zero.'));
        }
        $item = $this->lockItem($item);

        return $this->write($item, $wh, $milli, $valueCents, $date, $source, $entryId, $desc, $lotId);
    }

    /**
     * Stock out at the average cost (or at $valueCents when given, e.g. a purchase return at its bill price).
     * Returns the move; its value is negative. For an item kept by lot, the quantity is taken from $lotId,
     * or from the lots that expire first (FEFO) when no lot is given; then one move is written per lot and
     * the returned move (not saved) carries their total.
     */
    public function issue(Item $item, Warehouse $wh, int $milli, string $date, ?Model $source = null, ?int $entryId = null, ?string $desc = null, ?int $valueCents = null, ?int $lotId = null, bool $skipExpired = false): StockMove
    {
        $moves = $this->issueMoves($item, $wh, $milli, $date, $source, $entryId, $desc, $valueCents, $lotId, $skipExpired);
        if (count($moves) === 1) {
            return $moves[0];
        }
        $sum = array_sum(array_map(fn ($m) => Money::toCents($m->value), $moves));

        return (new StockMove)->forceFill(['item_id' => $item->id, 'warehouse_id' => $wh->id, 'date' => $date, 'quantity' => self::qty(-$milli), 'value' => Money::fromCents($sum)]);
    }

    /** @return StockMove[] the moves written (one per lot) */
    public function issueMoves(Item $item, Warehouse $wh, int $milli, string $date, ?Model $source = null, ?int $entryId = null, ?string $desc = null, ?int $valueCents = null, ?int $lotId = null, bool $skipExpired = false): array
    {
        if ($milli <= 0) {
            throw new AccountingException(__('Quantity must be greater than zero.'));
        }
        $item = $this->lockItem($item);
        $inWh = self::milli($item->qtyIn($wh->id));
        $negative = (bool) $item->company->allow_negative_stock;
        if ($inWh < $milli && ! $negative) {
            throw new AccountingException(__('Not enough stock of :i in :w: available :a, needed :n.', ['i' => $item->label, 'w' => $wh->name, 'a' => self::qty($inWh), 'n' => self::qty($milli)]));
        }
        $totalQty = self::milli($item->qty_on_hand);
        $totalValue = Money::toCents($item->stock_value);
        if ($valueCents === null) {
            // issuing everything takes the whole value, so no rounding residue stays behind
            $valueCents = $milli === $totalQty ? $totalValue : (int) round($milli * (float) $item->avg_cost / 10);
        }
        $parts = $item->track_lots || $lotId ? $this->pickLots($item, $wh, $milli, $date, $lotId, $skipExpired, $negative) : [[null, $milli]];
        $moves = [];
        $left = $valueCents;
        foreach ($parts as $i => [$lot, $q]) {
            $v = $i === array_key_last($parts) ? $left : (int) round($valueCents * $q / $milli);
            $left -= $v;
            $moves[] = $this->write($item, $wh, -$q, -$v, $date, $source, $entryId, $desc, $lot);
        }

        return $moves;
    }

    /**
     * Which lots a quantity comes out of: the given lot, else lots by earliest expiry, then earliest
     * production date (FEFO). Stock held before the item was kept by lot (no lot) is used last.
     *
     * @return array<int, array{0: ?int, 1: int}>
     */
    public function pickLots(Item $item, Warehouse $wh, int $milli, string $date, ?int $lotId = null, bool $skipExpired = false, bool $negative = false): array
    {
        if ($lotId) {
            $lot = StockLot::where('company_id', $item->company_id)->where('item_id', $item->id)->findOrFail($lotId);
            $have = self::milli($lot->qtyIn($wh->id));
            if ($have < $milli && ! $negative) {
                throw new AccountingException(__('Lot :l of :i has only :a in :w.', ['l' => $lot->lot_no, 'i' => $item->label, 'a' => self::qty($have), 'w' => $wh->name]));
            }
            if ($skipExpired && $lot->expiry_date && $lot->expiry_date->toDateString() < $date) {
                throw new AccountingException(__('Lot :l of :i expired on :d.', ['l' => $lot->lot_no, 'i' => $item->label, 'd' => $lot->expiry_date->format('Y-m-d')]));
            }

            return [[$lot->id, $milli]];
        }
        $parts = [];
        $left = $milli;
        $expired = [];
        foreach ($this->lotBalances($item, $wh->id) as $r) {
            if ($left <= 0) {
                break;
            }
            if ($skipExpired && $r->expiry_date && $r->expiry_date < $date) {
                $expired[] = $r->lot_no;

                continue;
            }
            $take = min($left, $r->milli);
            $parts[] = [$r->lot_id, $take];
            $left -= $take;
        }
        if ($left > 0) {
            $untracked = self::milli((string) StockMove::where('item_id', $item->id)->where('warehouse_id', $wh->id)->whereNull('lot_id')->sum('quantity'));
            if ($expired && $untracked < $left && ! $negative) {
                throw new AccountingException(__('Not enough unexpired stock of :i in :w. Expired lots: :l. Issue them as wastage instead.', ['i' => $item->label, 'w' => $wh->name, 'l' => implode('، ', $expired)]));
            }
            $parts[] = [null, $left];
        }

        return $parts;
    }

    /** Lots with stock in a warehouse, earliest expiry first. */
    public function lotBalances(Item $item, ?int $warehouseId = null): \Illuminate\Support\Collection
    {
        return DB::table('stock_moves as m')->join('stock_lots as l', 'l.id', '=', 'm.lot_id')
            ->where('m.item_id', $item->id)->when($warehouseId, fn ($q) => $q->where('m.warehouse_id', $warehouseId))
            ->groupBy('l.id', 'l.lot_no', 'l.expiry_date', 'l.production_date')
            ->selectRaw('l.id lot_id, l.lot_no, l.expiry_date, l.production_date, SUM(m.quantity) qty')
            ->havingRaw('SUM(m.quantity) > 0')
            ->orderByRaw('CASE WHEN l.expiry_date IS NULL THEN 1 ELSE 0 END')->orderBy('l.expiry_date')->orderBy('l.production_date')->orderBy('l.id')
            ->get()->map(function ($r) {
                $r->milli = self::milli((string) $r->qty);

                return $r;
            });
    }

    /**
     * The lot a receipt goes into. An item not kept by lot gets none. Without a lot number the document
     * number is used; without an expiry date the item's shelf life from the production date is used.
     */
    public function lotFor(Item $item, ?string $lotNo, ?string $productionDate, ?string $expiryDate, ?int $partyId, string $fallbackNo, string $date): ?int
    {
        if (! $item->tracksLots()) {
            return null;
        }
        $lotNo = trim((string) $lotNo);
        if ($lotNo === '') { // automatic number: the document's, kept apart per supplier
            $lotNo = $fallbackNo;
            $other = StockLot::where('company_id', $item->company_id)->where('item_id', $item->id)->where('lot_no', $lotNo)->first();
            if ($other && $partyId && $other->party_id && $other->party_id !== $partyId) {
                $lotNo .= '-'.$partyId;
            }
        }
        $production = $productionDate ?: ($item->validity_start_date?->toDateString() ?? $date);
        if (! $expiryDate && ! $productionDate && $item->validity_end_date) {
            $expiryDate = $item->validity_end_date->toDateString(); // the item's own validity dates are the default
        }
        if (! $expiryDate && $item->shelf_life_days) {
            $expiryDate = \Illuminate\Support\Carbon::parse($production)->addDays((int) $item->shelf_life_days)->toDateString();
        }
        $lot = StockLot::firstOrCreate(['company_id' => $item->company_id, 'item_id' => $item->id, 'lot_no' => $lotNo],
            ['production_date' => $production, 'expiry_date' => $expiryDate ?: null, 'party_id' => $partyId]);
        if (! $lot->wasRecentlyCreated && $expiryDate && ! $lot->expiry_date) {
            $lot->forceFill(['expiry_date' => $expiryDate])->save();
        }

        return $lot->id;
    }

    private function write(Item $item, Warehouse $wh, int $milli, int $valueCents, string $date, ?Model $source, ?int $entryId, ?string $desc, ?int $lotId = null): StockMove
    {
        if ($wh->company_id !== $item->company_id) {
            throw new AccountingException(__('Warehouse of another company.'));
        }
        $qtyAfter = self::milli($item->qty_on_hand) + $milli;
        $valueAfter = Money::toCents($item->stock_value) + $valueCents;
        // avg cost per base unit in AED with 6 decimals: fils / milli-units
        $avg = $qtyAfter > 0 ? round($valueAfter * 10 / $qtyAfter, 6) : ($milli > 0 ? round($valueCents * 10 / $milli, 6) : (float) $item->avg_cost);
        $move = StockMove::create([
            'company_id' => $item->company_id, 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'lot_id' => $lotId, 'date' => $date,
            'quantity' => self::qty($milli), 'unit_cost' => $milli !== 0 ? number_format(abs($valueCents) * 10 / abs($milli), 6, '.', '') : '0',
            'value' => Money::fromCents($valueCents), 'qty_after' => self::qty($qtyAfter), 'avg_cost_after' => number_format($avg, 6, '.', ''),
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(), 'journal_entry_id' => $entryId, 'description' => $desc,
        ]);
        $item->forceFill(['qty_on_hand' => self::qty($qtyAfter), 'stock_value' => Money::fromCents($valueAfter), 'avg_cost' => number_format($avg, 6, '.', '')])->save();

        return $move;
    }

    /** Undo the moves of a document (on cancellation): opposite moves at the same value. */
    public function reverseMoves(Model $source, string $date, ?int $entryId = null): void
    {
        foreach (StockMove::where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->orderBy('id')->get() as $m) {
            $item = Item::whereKey($m->item_id)->lockForUpdate()->firstOrFail();
            $this->write($item, $m->warehouse, -self::milli($m->quantity), -Money::toCents($m->value), $date, $source, $entryId, __('Reversal').' '.($m->description ?? ''), $m->lot_id);
        }
    }

    /** Amending a posted document: take its moves back out of stock and remove them; new moves follow. */
    public function removeMoves(Model $source): void
    {
        $moves = StockMove::where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->orderByDesc('id')->get();
        foreach ($moves as $m) {
            $item = Item::whereKey($m->item_id)->lockForUpdate()->firstOrFail();
            $qty = self::milli($item->qty_on_hand) - self::milli($m->quantity);
            $value = Money::toCents($item->stock_value) - Money::toCents($m->value);
            $avg = $qty > 0 ? round($value * 10 / $qty, 6) : (float) $item->avg_cost;
            $item->forceFill(['qty_on_hand' => self::qty($qty), 'stock_value' => Money::fromCents($value), 'avg_cost' => number_format($avg, 6, '.', '')])->save();
            StockMove::whereKey($m->id)->delete(); // query delete: the model guard is for ordinary deletes
        }
    }

    // ---------- Stock documents ----------

    public function saveDocument(StockDocument $d, array $lines, User $user): StockDocument
    {
        $this->posting->authorize($user, Perm::INVENTORY_MANAGE);
        if ($d->exists && $d->getOriginal('status') !== 'draft') {
            throw new AccountingException(__('A posted document cannot be modified.'));
        }
        if (! $lines) {
            throw new AccountingException(__('Add at least one line.'));
        }
        if ($d->type === 'transfer' && (! $d->to_warehouse_id || $d->to_warehouse_id === $d->warehouse_id)) {
            throw new AccountingException(__('Choose a different destination warehouse.'));
        }
        if ($d->type === 'landed_cost' && Money::toCents($d->amount) <= 0) {
            throw new AccountingException(__('Enter the landed cost amount.'));
        }

        $this->validateLines($d, array_values($lines));

        return DB::transaction(function () use ($d, $lines, $user) {
            $d->created_by ??= $user->id;
            $d->status = 'draft';
            $d->save();
            $d->lines()->delete();
            foreach (array_values($lines) as $i => $l) {
                $d->lines()->create([
                    'item_id' => $l['item_id'] ?? null, 'quantity' => $l['quantity'] ?? 0, 'unit_cost' => $l['unit_cost'] ?? null,
                    'invoice_id' => $l['invoice_id'] ?? null, 'sort' => $i,
                    'role' => $d->type === 'production' ? (($l['role'] ?? null) === 'output' ? 'output' : 'input') : null,
                    'lot_id' => ($l['lot_id'] ?? null) ?: null, 'lot_no' => trim((string) ($l['lot_no'] ?? '')) ?: null,
                    'production_date' => ($l['production_date'] ?? null) ?: null, 'expiry_date' => ($l['expiry_date'] ?? null) ?: null,
                    'input_quantity' => $d->type === 'processing' ? (($l['input_quantity'] ?? null) ?: 0) : null,
                    'cost_share' => $d->type === 'production' && ($l['role'] ?? null) === 'output' && ($l['cost_share'] ?? '') !== '' && $l['cost_share'] !== null ? $l['cost_share'] : null,
                ]);
            }
            AuditLog::record($d->wasRecentlyCreated ? 'created' : 'updated', $d, null, $d->only(['type', 'date', 'warehouse_id']));

            return $d->fresh('lines');
        });
    }

    private function validateLines(StockDocument $d, array $lines): void
    {
        foreach ($lines as $i => $l) {
            $n = $i + 1;
            if ($d->type === 'processing') {
                $before = self::milli($l['input_quantity'] ?? 0);
                $after = self::milli($l['quantity'] ?? 0);
                if ($before <= 0 || $after < 0 || $after > $before) {
                    throw new AccountingException(__('Line :n: the quantity after processing must be between zero and the quantity before.', ['n' => $n]));
                }
            } elseif ($d->type !== 'landed_cost' && $d->type !== 'count' && self::milli($l['quantity'] ?? 0) <= 0) {
                throw new AccountingException(__('Line :n: quantity must be greater than zero.', ['n' => $n]));
            }
            if (! empty($l['expiry_date']) && ! empty($l['production_date']) && $l['expiry_date'] < $l['production_date']) {
                throw new AccountingException(__('Line :n: the expiry date is before the production date.', ['n' => $n]));
            }
        }
        if ($d->type === 'count') {
            $keys = array_map(fn ($l) => ($l['item_id'] ?? '').'/'.(($l['lot_id'] ?? null) ?: ''), $lines);
            if (count($keys) !== count(array_unique($keys))) {
                throw new AccountingException(__('An item (or lot) appears twice in the count.'));
            }
            $byItem = collect($lines)->groupBy('item_id');
            foreach ($byItem as $group) {
                if ($group->count() > 1 && $group->contains(fn ($l) => empty($l['lot_id']))) {
                    throw new AccountingException(__('Count an item either as a whole or lot by lot, not both.'));
                }
            }
        }
        if ($d->type === 'production') {
            $roles = array_map(fn ($l) => ($l['role'] ?? 'input') === 'output' ? 'output' : 'input', $lines);
            if (! in_array('input', $roles, true) || ! in_array('output', $roles, true)) {
                throw new AccountingException(__('Add at least one consumed item and one produced item.'));
            }
            $shares = array_map(fn ($l) => $l['cost_share'] ?? null, array_filter($lines, fn ($l) => ($l['role'] ?? null) === 'output'));
            $given = array_filter($shares, fn ($v) => $v !== null && $v !== '');
            if ($given && (count($given) !== count($shares) || abs(array_sum(array_map('floatval', $given)) - 100) > 0.001)) {
                throw new AccountingException(__('Cost shares of the produced items must all be filled in and add up to 100%, or all be left empty.'));
            }
            if (Money::toCents($d->amount ?? 0) > 0 && ! $d->counter_account_id) {
                throw new AccountingException(__('Choose the account to credit for the additional cost.'));
            }
        }
    }

    /** Receiving line of a stock document: its lot (created when needed) or none for an item not kept by lot. */
    private function lineLot(\App\Models\StockDocumentLine $l, string $number, string $date, ?string $defaultExpiry = null): ?int
    {
        if ($l->lot_id) {
            return $l->lot_id;
        }
        $lot = $this->lotFor($l->item, $l->lot_no, $l->production_date?->toDateString(), $l->expiry_date?->toDateString() ?? $defaultExpiry, null, $number, $date);
        if ($lot) {
            $l->forceFill(['lot_id' => $lot])->save();
        }

        return $lot;
    }

    /** Book quantity of a count line: of its lot when one is chosen, else of the item, in the warehouse. */
    public function bookQuantity(\App\Models\StockDocumentLine $l, int $warehouseId): int
    {
        return $l->lot_id
            ? self::milli((string) StockMove::where('lot_id', $l->lot_id)->where('warehouse_id', $warehouseId)->sum('quantity'))
            : self::milli($l->item->qtyIn($warehouseId));
    }

    /**
     * Disassembly / production: the consumed items leave stock at average cost; their cost plus any
     * additional cost is shared over the produced items by the cost shares entered (%), else by sales
     * value (quantity × sale price), else by quantity. The difference in quantity is the loss.
     */
    private function postProduction(StockDocument $d, string $date, string $number, string $desc, \Closure $add, \Closure $invAcc, bool $periodic, ?int $purchases): void
    {
        $inputs = $d->lines->where('role', 'input')->values();
        $outputs = $d->lines->where('role', 'output')->values();
        $total = 0;
        $expiry = null;
        $sourceLot = null;
        foreach ($inputs as $l) {
            $moves = $this->issueMoves($l->item, $d->warehouse, self::milli($l->quantity), $date, $d, null, __('Consumed').' — '.$desc, null, $l->lot_id);
            $cents = -array_sum(array_map(fn ($m) => Money::toCents($m->value), $moves));
            $total += $cents;
            $lots = array_values(array_unique(array_map(fn ($m) => $m->lot_id, $moves)));
            $l->forceFill(['value' => Money::fromCents($cents), 'unit_cost' => number_format($cents * 10 / max(1, self::milli($l->quantity)), 6, '.', ''),
                'lot_id' => $l->lot_id ?? (count($lots) === 1 ? $lots[0] : null)])->save();
            if (! $periodic) {
                $add($invAcc($l->item), -$cents, __('Consumed').' — '.$l->item->name_ar);
            }
            foreach ($moves as $m) {
                $lot = $m->lot_id ? StockLot::find($m->lot_id) : null;
                $sourceLot ??= $lot?->lot_no;
                if ($lot?->expiry_date && (! $expiry || $lot->expiry_date->toDateString() < $expiry)) {
                    $expiry = $lot->expiry_date->toDateString(); // outputs keep the earliest expiry of what they came from
                }
            }
        }
        $extra = Money::toCents($d->amount ?? 0);
        if ($extra > 0) {
            $add($d->counter_account_id, -$extra, __('Additional cost').' — '.$desc);
            if ($periodic) {
                $add($purchases, $extra, __('Additional cost').' — '.$desc);
            }
        }
        $cost = $total + $extra;
        $shares = $outputs->every(fn ($l) => $l->cost_share !== null);
        $weights = $outputs->map(function ($l) use ($shares, $d) {
            if ($shares) {
                return (float) $l->cost_share;
            }
            $q = self::milli($l->quantity);

            return $d->allocation === 'quantity' ? $q : $q * (float) $l->item->sale_price;
        })->all();
        if (array_sum($weights) <= 0) {
            $weights = $outputs->map(fn ($l) => self::milli($l->quantity))->all();
        }
        $sum = array_sum($weights);
        $left = $cost;
        foreach ($outputs as $i => $l) {
            $share = $i === $outputs->count() - 1 ? $left : (int) round($cost * $weights[$i] / $sum);
            $left -= $share;
            if (! $l->lot_id && ! $l->lot_no && $sourceLot) {
                $l->lot_no = $sourceLot; // keeps the trace back to the source lot
            }
            $lot = $this->lineLot($l, $number, $date, $expiry);
            $this->receive($l->item, $d->warehouse, self::milli($l->quantity), $share, $date, $d, null, __('Produced').' — '.$desc, $lot);
            $l->forceFill(['value' => Money::fromCents($share), 'unit_cost' => number_format($share * 10 / max(1, self::milli($l->quantity)), 6, '.', '')])->save();
            if (! $periodic) {
                $add($invAcc($l->item), $share, __('Produced').' — '.$l->item->name_ar);
            }
        }
    }

    /** Stock count: freeze the book quantities and the differences, and send them for review. */
    public function submitCount(StockDocument $d, User $user): StockDocument
    {
        $this->posting->authorize($user, Perm::INVENTORY_MANAGE);

        return DB::transaction(function () use ($d, $user) {
            $d = StockDocument::whereKey($d->id)->lockForUpdate()->with('lines.item')->firstOrFail();
            if ($d->type !== 'count' || $d->status !== 'draft') {
                throw new AccountingException(__('Only a draft count can be sent for review.'));
            }
            foreach ($d->lines as $l) {
                $book = $this->bookQuantity($l, $d->warehouse_id);
                $diff = self::milli($l->quantity) - $book;
                $value = $diff > 0 ? (int) round($diff * (float) $l->item->avg_cost / 10) : -(int) round(-$diff * (float) $l->item->avg_cost / 10);
                $l->forceFill(['system_quantity' => self::qty($book), 'unit_cost' => $l->item->avg_cost, 'value' => Money::fromCents($value)])->save();
            }
            $d->forceFill(['status' => 'review', 'reviewed_by' => $user->id, 'reviewed_at' => now()])->saveQuietly();
            AuditLog::record('submitted', $d, ['status' => 'draft'], ['status' => 'review']);

            return $d;
        });
    }

    /** A count under review goes back to draft to correct the counted quantities. */
    public function countBackToDraft(StockDocument $d, User $user, ?string $reason = null): StockDocument
    {
        $this->posting->authorize($user, Perm::INVENTORY_MANAGE);
        if ($d->status !== 'review') {
            throw new AccountingException(__('Only a count under review can be sent back to draft.'));
        }
        $d->lines()->update(['system_quantity' => null, 'value' => null]);
        $d->forceFill(['status' => 'draft', 'reviewed_by' => null, 'reviewed_at' => null])->saveQuietly();
        AuditLog::record('returned_to_draft', $d, ['status' => 'review'], ['status' => 'draft'], $reason);

        return $d;
    }

    /** Count sheet: one line per item (and per lot) with stock in the warehouse, counted = book quantity to start. */
    public function fillCount(StockDocument $d, User $user): int
    {
        $this->posting->authorize($user, Perm::INVENTORY_MANAGE);
        if ($d->type !== 'count' || $d->status !== 'draft' || ! $d->warehouse_id) {
            throw new AccountingException(__('Only a draft count can be filled.'));
        }
        $have = $d->lines->map(fn ($l) => $l->item_id.'/'.($l->lot_id ?: ''))->all();
        $sort = (int) $d->lines->max('sort');
        $added = 0;
        $balances = DB::table('stock_moves')->where('company_id', $d->company_id)->where('warehouse_id', $d->warehouse_id)
            ->groupBy('item_id', 'lot_id')->selectRaw('item_id, lot_id, SUM(quantity) qty')->havingRaw('SUM(quantity) <> 0')->get();
        $items = Item::whereIn('id', $balances->pluck('item_id')->unique())->get()->keyBy('id');
        foreach ($balances->sortBy(fn ($r) => $items[$r->item_id]->code.'/'.$r->lot_id) as $r) {
            $item = $items[$r->item_id];
            $lot = $item->track_lots ? $r->lot_id : null;
            if ($item->track_lots && ! $lot && $balances->where('item_id', $item->id)->whereNotNull('lot_id')->isNotEmpty()) {
                continue; // stock from before lots were kept is counted inside the lots of the item
            }
            $key = $item->id.'/'.($lot ?: '');
            if (in_array($key, $have, true)) {
                continue;
            }
            $qty = $lot ? (string) $r->qty : $item->qtyIn($d->warehouse_id);
            $d->lines()->create(['item_id' => $item->id, 'lot_id' => $lot, 'quantity' => $qty, 'sort' => ++$sort]);
            $have[] = $key;
            $added++;
        }

        return $added;
    }

    public function postDocument(StockDocument $d, User $user): StockDocument
    {
        $this->posting->authorize($user, Perm::INVENTORY_POST);

        return DB::transaction(function () use ($d, $user) {
            $d = StockDocument::whereKey($d->id)->lockForUpdate()->with('lines.item')->firstOrFail();
            if ($d->type === 'count' && $d->status !== 'review') {
                throw new AccountingException(__('Compute the count differences and send them for review before approving.'));
            }
            if ($d->type !== 'count' && $d->status !== 'draft') {
                throw new AccountingException(__('Only drafts can be posted.'));
            }
            $this->posting->periodFor($d->company_id, $d->date->toDateString()); // fail early on a closed period
            $number = $this->sequences->next($d->company_id, StockDocument::PREFIX[$d->type], (int) $d->date->format('Y'));
            $date = $d->date->toDateString();
            $desc = __(StockDocument::TYPES[$d->type]).' '.$number.($d->description ? ' — '.$d->description : '');
            $journal = [];
            $add = function (int $accountId, int $cents, string $text) use (&$journal) {
                if ($cents === 0) {
                    return;
                }
                $journal[] = ['account_id' => $accountId, 'debit' => $cents > 0 ? Money::fromCents($cents) : 0, 'credit' => $cents < 0 ? Money::fromCents(-$cents) : 0, 'description' => $text];
            };
            $invAcc = fn (Item $i) => $i->inventory_account_id ?? $d->company->systemAccount('inventory')?->id;
            $variance = $d->company->systemAccount('inventory_variance')?->id;
            // Periodic inventory: the inventory account moves only with the opening stock and the closing
            // adjustment; consumption is taken out of purchases, count differences and landed costs stay in cost of sales.
            $periodic = $d->company->isPeriodic();
            $purchases = $d->company->systemAccount('cogs')?->id;

            switch ($d->type) {
                case 'opening':
                case 'issue':
                    if (! $d->counter_account_id) {
                        throw new AccountingException($d->type === 'opening' ? __('Choose the opening balance account (equity).') : __('Choose the expense / cost account.'));
                    }
                    foreach ($d->lines as $l) {
                        $q = self::milli($l->quantity);
                        if ($d->type === 'opening') {
                            $cents = (int) round($q * (float) $l->unit_cost / 10);
                            $this->receive($l->item, $d->warehouse, $q, $cents, $date, $d, null, $desc, $this->lineLot($l, $number, $date));
                        } else {
                            $cents = Money::toCents($this->issue($l->item, $d->warehouse, $q, $date, $d, null, $desc, null, $l->lot_id)->value); // negative
                        }
                        $l->forceFill(['value' => Money::fromCents(abs($cents))])->save();
                        $add($periodic && $d->type === 'issue' ? $purchases : $invAcc($l->item), $cents, $l->item->name_ar);
                        $add($d->counter_account_id, -$cents, $l->item->name_ar);
                    }
                    break;
                case 'transfer':
                    foreach ($d->lines as $l) {
                        $q = self::milli($l->quantity);
                        foreach ($this->issueMoves($l->item, $d->warehouse, $q, $date, $d, null, $desc, null, $l->lot_id) as $out) {
                            $this->receive($l->item, $d->toWarehouse, -self::milli($out->quantity), -Money::toCents($out->value), $date, $d, null, $desc, $out->lot_id);
                        }
                    }
                    break; // same company and account: no journal effect
                case 'processing':
                    // Quantity before (e.g. received weight) and after processing: the loss leaves stock.
                    // Absorbed: the loss carries no value, so the cost of what is left rises. Expensed: the loss
                    // is valued at average cost and charged to the chosen account.
                    $expense = $d->loss_treatment === 'expense';
                    $lossAccount = $d->counter_account_id ?? $variance;
                    foreach ($d->lines as $l) {
                        $loss = self::milli($l->input_quantity) - self::milli($l->quantity);
                        if ($loss <= 0) {
                            continue;
                        }
                        $cents = Money::toCents($this->issue($l->item, $d->warehouse, $loss, $date, $d, null, __('Processing loss').' — '.$desc, $expense ? null : 0, $l->lot_id)->value);
                        $l->forceFill(['value' => Money::fromCents(abs($cents))])->save();
                        if ($expense) {
                            $add($periodic ? $purchases : $invAcc($l->item), $cents, __('Processing loss').' — '.$l->item->name_ar);
                            $add($lossAccount, -$cents, __('Processing loss').' — '.$l->item->name_ar);
                        }
                    }
                    break;
                case 'production':
                    $this->postProduction($d, $date, $number, $desc, $add, $invAcc, $periodic, $purchases);
                    break;
                case 'count':
                    foreach ($d->lines as $l) {
                        $book = $this->bookQuantity($l, $d->warehouse_id);
                        if ($l->system_quantity !== null && $book !== self::milli($l->system_quantity)) {
                            throw new AccountingException(__('Stock of :i changed after the differences were computed. Send the count back to draft and compute them again.', ['i' => $l->item->label]));
                        }
                        $counted = self::milli($l->quantity);
                        $l->forceFill(['system_quantity' => self::qty($book)])->save();
                        $diff = $counted - $book;
                        if ($diff > 0) {
                            $cents = (int) round($diff * (float) $l->item->avg_cost / 10);
                            $this->receive($l->item, $d->warehouse, $diff, $cents, $date, $d, null, __('Count surplus'), $l->lot_id ?: $this->lineLot($l, $number, $date));
                        } elseif ($diff < 0) {
                            $cents = Money::toCents($this->issue($l->item, $d->warehouse, -$diff, $date, $d, null, __('Count shortage'), null, $l->lot_id)->value);
                        } else {
                            continue;
                        }
                        $l->forceFill(['value' => Money::fromCents($cents)])->save();
                        if ($periodic) {
                            continue; // reflected in the closing stock value
                        }
                        $add($invAcc($l->item), $cents, $l->item->name_ar);
                        $add($d->counter_account_id ?? $variance, -$cents, __('Inventory count difference').' — '.$l->item->name_ar);
                    }
                    break;
                case 'landed_cost':
                    $total = Money::toCents($d->amount);
                    if (! $d->counter_account_id) {
                        throw new AccountingException(__('Choose the account to credit (freight / customs payable or clearing).'));
                    }
                    // allocate over the stock lines of the selected bills, by value or by quantity
                    $targets = [];
                    foreach ($d->lines as $l) {
                        $bill = $l->invoice;
                        if (! $bill || $bill->company_id !== $d->company_id || $bill->kind !== 'purchase' || $bill->status !== 'posted') {
                            throw new AccountingException(__('Landed costs are charged to posted purchase bills.'));
                        }
                        foreach ($bill->lines()->whereNotNull('item_id')->with('item')->get() as $bl) {
                            if ($bl->item?->isStock()) {
                                $targets[] = [$bl, $d->allocation === 'quantity' ? self::baseMilli($bl->quantity, $bl->unit_factor) : Money::toCents($bl->net) * $bill->fx_rate];
                            }
                        }
                    }
                    $weight = array_sum(array_column($targets, 1));
                    if (! $targets || $weight <= 0) {
                        throw new AccountingException(__('The selected bills have no stock items.'));
                    }
                    $left = $total;
                    foreach ($targets as $i => [$bl, $w]) {
                        $share = $i === array_key_last($targets) ? $left : (int) round($total * $w / $weight);
                        $left -= $share;
                        if ($share === 0) {
                            continue;
                        }
                        $item = Item::whereKey($bl->item_id)->lockForUpdate()->firstOrFail();
                        if (self::milli($item->qty_on_hand) <= 0) { // nothing left in stock: the cost belongs to cost of sales
                            $add($item->cogs_account_id ?? $d->company->systemAccount('cogs')->id, $share, __('Landed cost').' — '.$item->name_ar);

                            continue;
                        }
                        // value only, no quantity: raises the average cost of what is in stock
                        $this->write($item, $bl->warehouse ?? $d->warehouse, 0, $share, $date, $d, null, __('Landed cost').' '.$bl->invoice->number);
                        $add($periodic ? ($d->company->systemAccount('freight_in')?->id ?? $purchases) : $invAcc($item), $share, __('Landed cost').' — '.$item->name_ar);
                    }
                    $add($d->counter_account_id, -$total, $desc);
                    break;
                case 'closing':
                    // Periodic inventory, end of period: set each inventory account to the value of the stock
                    // on hand (weighted average) against cost of sales. COGS = opening + purchases − closing.
                    if (! $periodic) {
                        throw new AccountingException(__('The closing stock adjustment is used with the periodic inventory system.'));
                    }
                    foreach ($this->closingAdjustments($d->company, $date) as $accountId => $diff) {
                        $add($accountId, $diff, __('Closing stock').' '.$date);
                        $add($purchases, -$diff, __('Change in inventory').' '.$date);
                    }
                    break;
            }

            $entryId = null;
            if ($journal) {
                $entry = $this->posting->postGenerated($d, 'stock', StockDocument::PREFIX[$d->type], ['company_id' => $d->company_id, 'branch_id' => $d->branch_id, 'date' => $date, 'description' => $desc], $journal, $user, $number);
                $entryId = $entry->id;
                StockMove::where('source_type', $d->getMorphClass())->where('source_id', $d->id)->toBase()->update(['journal_entry_id' => $entryId]);
            }
            $was = $d->status;
            $d->forceFill(['status' => 'posted', 'number' => $number, 'journal_entry_id' => $entryId, 'posted_by' => $user->id])->saveQuietly();
            AuditLog::record($was === 'review' ? 'approved' : 'posted', $d, ['status' => $was], ['status' => 'posted', 'number' => $number]);

            return $d;
        });
    }

    /**
     * Per inventory account: stock value on hand at $date minus the account's book balance, in fils.
     *
     * @return array<int, int>
     */
    public function closingAdjustments(\App\Models\Company $company, string $date): array
    {
        $fallback = $company->systemAccount('inventory')?->id;
        $stock = DB::table('stock_moves as m')->join('items as i', 'i.id', '=', 'm.item_id')
            ->where('m.company_id', $company->id)->where('m.date', '<=', $date)
            ->groupBy('i.inventory_account_id')->selectRaw('i.inventory_account_id acc, SUM(m.value) v')->get();
        $values = [];
        foreach ($stock as $r) {
            $acc = $r->acc ?? $fallback;
            $values[$acc] = ($values[$acc] ?? 0) + Money::toCents((string) $r->v);
        }
        $accounts = array_unique(array_filter(array_merge(array_keys($values), [$fallback], Item::where('company_id', $company->id)->whereNotNull('inventory_account_id')->pluck('inventory_account_id')->all())));
        $sums = app(ReportService::class)->sums($company, null, $date);
        $out = [];
        foreach ($accounts as $acc) {
            $diff = ($values[$acc] ?? 0) - (($sums[$acc]['d'] ?? 0) - ($sums[$acc]['c'] ?? 0));
            if ($diff !== 0) {
                $out[$acc] = $diff;
            }
        }

        return $out;
    }

    /** Periodic inventory: create and post the closing stock adjustment for a date. */
    public function postClosing(\App\Models\Company $company, string $date, int $branchId, User $user): StockDocument
    {
        $d = StockDocument::create(['company_id' => $company->id, 'branch_id' => $branchId, 'type' => 'closing', 'date' => $date,
            'description' => __('Closing stock adjustment'), 'status' => 'draft', 'created_by' => $user->id]);

        return $this->postDocument($d, $user);
    }

    public function cancelDocument(StockDocument $d, User $user, string $reason): StockDocument
    {
        $this->posting->authorize($user, Perm::INVENTORY_POST);
        if (trim($reason) === '') {
            throw new AccountingException(__('A reason is required.'));
        }

        return DB::transaction(function () use ($d, $user, $reason) {
            if ($d->status !== 'posted') {
                throw new AccountingException(__('Only posted documents can be cancelled.'));
            }
            $rev = $d->journalEntry ? $this->posting->reverse($d->journalEntry, $user, $reason, null, system: true) : null;
            $this->reverseMoves($d, now()->toDateString(), $rev?->id);
            $d->status = 'cancelled';
            $d->save();
            AuditLog::record('cancelled', $d, ['status' => 'posted'], ['status' => 'cancelled'], $reason);

            return $d;
        });
    }
}
