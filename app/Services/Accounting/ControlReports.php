<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\StockDocument;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Review and reconciliation figures: stock movement by kind, losses, item and customer profitability,
 * credit position, supplier dues, and the checks of the stock and party sub-ledgers against the ledger.
 * Amounts are fils (int), quantities milli base units (int).
 */
class ControlReports
{
    /** Movement kinds, in column order; in = adds to stock, out = takes from it, net = either way. */
    public const MOVE_KINDS = [
        'purchases' => 'Purchases', 'sales_returns' => 'Sales returns', 'opening_doc' => 'Opening stock document',
        'sales' => 'Sales', 'purchase_returns' => 'Purchase returns', 'issues' => 'Issues',
        'transfers' => 'Transfers', 'processing' => 'Processing and production', 'adjustments' => 'Adjustments',
    ];

    public function __construct(private ReportService $reports) {}

    private static function invoiceClass(): string { return (new Invoice)->getMorphClass(); }

    private static function documentClass(): string { return (new StockDocument)->getMorphClass(); }

    private static function dayBefore(string $date): string { return Carbon::parse($date)->subDay()->toDateString(); }

    /** Kind of a stock move from its source document. */
    private static function moveKind(?string $sourceType, ?string $invKind, ?string $docType): string
    {
        if ($sourceType === self::invoiceClass()) {
            return match ($invKind) { 'sale' => 'sales', 'sale_return' => 'sales_returns', 'purchase' => 'purchases', 'purchase_return' => 'purchase_returns', default => 'adjustments' };
        }
        if ($sourceType === self::documentClass()) {
            return match ($docType) {
                'opening' => 'opening_doc', 'issue' => 'issues', 'transfer' => 'transfers',
                'processing', 'production' => 'processing', default => 'adjustments',
            };
        }

        return 'adjustments';
    }

    /**
     * Stock movement per warehouse and item between two dates: opening, each kind of movement, closing.
     * @return array<int, array{warehouse: string, rows: array, totals: array}>
     */
    public function stockMovement(Company $company, string $from, string $to, ?int $warehouseId = null): array
    {
        $before = DB::table('stock_moves')->where('company_id', $company->id)->where('date', '<', $from)
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->groupBy('warehouse_id', 'item_id')->selectRaw('warehouse_id, item_id, SUM(quantity) q, SUM(value) v')->get();
        $moves = DB::table('stock_moves as m')
            ->leftJoin('invoices as i', fn ($j) => $j->on('i.id', '=', 'm.source_id')->where('m.source_type', self::invoiceClass()))
            ->leftJoin('stock_documents as d', fn ($j) => $j->on('d.id', '=', 'm.source_id')->where('m.source_type', self::documentClass()))
            ->where('m.company_id', $company->id)->whereBetween('m.date', [$from, $to])
            ->when($warehouseId, fn ($q) => $q->where('m.warehouse_id', $warehouseId))
            ->groupBy('m.warehouse_id', 'm.item_id', 'm.source_type', 'i.kind', 'd.type')
            ->selectRaw('m.warehouse_id, m.item_id, m.source_type, i.kind inv_kind, d.type doc_type, SUM(m.quantity) q, SUM(m.value) v')->get();

        $blank = ['open_q' => 0, 'open_v' => 0, 'close_q' => 0, 'close_v' => 0];
        foreach (array_keys(self::MOVE_KINDS) as $k) {
            $blank[$k.'_q'] = 0;
            $blank[$k.'_v'] = 0;
        }
        $grid = [];
        foreach ($before as $r) {
            $grid[$r->warehouse_id][$r->item_id] ??= $blank;
            $grid[$r->warehouse_id][$r->item_id]['open_q'] += InventoryService::milli((string) $r->q);
            $grid[$r->warehouse_id][$r->item_id]['open_v'] += Money::toCents((string) $r->v);
        }
        foreach ($moves as $r) {
            $k = self::moveKind($r->source_type, $r->inv_kind, $r->doc_type);
            $grid[$r->warehouse_id][$r->item_id] ??= $blank;
            $grid[$r->warehouse_id][$r->item_id][$k.'_q'] += InventoryService::milli((string) $r->q);
            $grid[$r->warehouse_id][$r->item_id][$k.'_v'] += Money::toCents((string) $r->v);
        }
        $items = \App\Models\Item::whereIn('id', collect($grid)->flatMap(fn ($w) => array_keys($w))->unique())->get()->keyBy('id');
        $warehouses = \App\Models\Warehouse::whereIn('id', array_keys($grid))->orderBy('code')->get();

        $out = [];
        foreach ($warehouses as $wh) {
            $rows = [];
            $tot = $blank;
            foreach ($grid[$wh->id] as $itemId => $r) {
                $r['close_q'] = $r['open_q'];
                $r['close_v'] = $r['open_v'];
                foreach (array_keys(self::MOVE_KINDS) as $k) {
                    $r['close_q'] += $r[$k.'_q'];
                    $r['close_v'] += $r[$k.'_v'];
                }
                if (! array_filter($r)) {
                    continue;
                }
                foreach ($r as $k => $v) {
                    $tot[$k] += $v;
                }
                $rows[] = ['item' => $items[$itemId]] + $r;
            }
            usort($rows, fn ($a, $b) => strcmp($a['item']->code, $b['item']->code));
            if ($rows) {
                $out[] = ['warehouse' => $wh->name, 'rows' => $rows, 'totals' => $tot];
            }
        }

        return $out;
    }

    public const LOSS_KINDS = ['processing' => 'Processing loss', 'count' => 'Count shortage', 'issue' => 'Issue (spoilage or use)'];

    /**
     * Stock that left without a sale: processing loss, count shortage and issues to an expense account.
     * Each row keeps the document, item, lot, quantity, value and the reason (account and description).
     */
    public function losses(Company $company, string $from, string $to, ?int $warehouseId = null, ?string $kind = null): array
    {
        $rows = DB::table('stock_moves as m')
            ->join('stock_documents as d', fn ($j) => $j->on('d.id', '=', 'm.source_id')->where('m.source_type', self::documentClass()))
            ->join('items as it', 'it.id', '=', 'm.item_id')->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('stock_lots as lot', 'lot.id', '=', 'm.lot_id')->leftJoin('accounts as a', 'a.id', '=', 'd.counter_account_id')
            ->where('m.company_id', $company->id)->whereBetween('m.date', [$from, $to])->where('d.status', 'posted')
            ->whereIn('d.type', ['processing', 'count', 'issue'])
            ->when($warehouseId, fn ($q) => $q->where('m.warehouse_id', $warehouseId))
            ->when($kind, fn ($q) => $q->where('d.type', $kind))
            ->groupBy('d.id', 'd.type', 'd.number', 'd.description', 'd.loss_treatment', 'm.date', 'm.item_id', 'it.code', 'it.name_ar', 'it.unit', 'w.name_ar', 'lot.lot_no', 'a.code', 'a.name_ar')
            ->orderBy('m.date')->orderBy('d.id')
            ->selectRaw('d.id doc_id, d.type, d.number, d.description, d.loss_treatment, m.date, m.item_id, it.code, it.name_ar item, it.unit, w.name_ar warehouse, lot.lot_no, a.code acc_code, a.name_ar acc_name, SUM(m.quantity) q, SUM(m.value) v')
            ->get();

        $out = [];
        $totals = array_fill_keys(array_keys(self::LOSS_KINDS), ['q' => 0, 'v' => 0, 'n' => 0]);
        foreach ($rows as $r) {
            $q = -InventoryService::milli((string) $r->q);
            if ($q <= 0) {
                continue; // count surplus, or a reversed document netting to nothing
            }
            $v = -Money::toCents((string) $r->v);
            $reason = match ($r->type) {
                'processing' => $r->loss_treatment === 'expense' ? __('Charged to').' '.trim($r->acc_code.' '.$r->acc_name) : __('Absorbed into the cost of what is left'),
                'count' => __('Physical count difference'),
                default => trim($r->acc_code.' '.$r->acc_name),
            };
            $out[] = ['doc_id' => $r->doc_id, 'kind' => $r->type, 'number' => $r->number, 'date' => (string) $r->date, 'item_id' => $r->item_id,
                'item' => $r->code.' · '.$r->item, 'unit' => $r->unit, 'warehouse' => $r->warehouse, 'lot' => $r->lot_no, 'qty' => $q, 'value' => $v,
                'reason' => $reason.($r->description ? ' — '.$r->description : '')];
            $totals[$r->type]['q'] += $q;
            $totals[$r->type]['v'] += $v;
            $totals[$r->type]['n']++;
        }

        return ['rows' => $out, 'totals' => $totals];
    }

    /** Opening and closing stock value per item (all warehouses). @return array<int, array{open: int, close: int}> */
    private function stockValues(Company $company, string $from, string $to): array
    {
        $r = DB::table('stock_moves')->where('company_id', $company->id)->where('date', '<=', $to)->groupBy('item_id')
            ->selectRaw('item_id, SUM(CASE WHEN date < ? THEN value ELSE 0 END) o, SUM(value) c', [$from])->get();

        return $r->mapWithKeys(fn ($x) => [$x->item_id => ['open' => Money::toCents((string) $x->o), 'close' => Money::toCents((string) $x->c)]])->all();
    }

    /** Sales lines (sales less returns) grouped by $by: net before VAT in AED, cost, base quantity. */
    private function salesBy(Company $company, string $from, string $to, string $by, ?int $branchId = null)
    {
        return DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->where('i.company_id', $company->id)->where('i.status', 'posted')->whereIn('i.kind', ['sale', 'sale_return'])
            ->whereBetween('i.date', [$from, $to])->when($branchId, fn ($q) => $q->where('i.branch_id', $branchId))
            ->groupBy($by)
            ->selectRaw("$by k,
                SUM(CASE WHEN i.kind = 'sale' THEN l.net * COALESCE(NULLIF(i.fx_rate, 0), 1) ELSE 0 END) sales,
                SUM(CASE WHEN i.kind = 'sale_return' THEN l.net * COALESCE(NULLIF(i.fx_rate, 0), 1) ELSE 0 END) returns,
                SUM(CASE WHEN i.kind = 'sale' THEN COALESCE(l.cost, 0) ELSE -COALESCE(l.cost, 0) END) cost,
                SUM(CASE WHEN i.kind = 'sale' THEN l.quantity * l.unit_factor ELSE -l.quantity * l.unit_factor END) qty")
            ->get()->keyBy('k');
    }

    /** Per stock item: net sales, cost of sales, margin, average stock, turnover and days in stock. */
    public function itemTurnover(Company $company, string $from, string $to, ?int $branchId = null): array
    {
        $sales = $this->salesBy($company, $from, $to, 'l.item_id', $branchId);
        $values = $this->stockValues($company, $from, $to);
        $days = max(1, Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1);
        $ids = collect(array_keys($values))->merge($sales->keys()->filter())->unique();
        $rows = [];
        $tot = ['sales' => 0, 'cost' => 0, 'margin' => 0, 'avg' => 0];
        foreach (\App\Models\Item::whereIn('id', $ids)->orderBy('code')->get() as $item) {
            $s = $sales[$item->id] ?? null;
            $net = $s ? (int) round(Money::toCents((string) $s->sales) - Money::toCents((string) $s->returns)) : 0;
            $cost = $s ? Money::toCents((string) $s->cost) : 0;
            $v = $values[$item->id] ?? ['open' => 0, 'close' => 0];
            $avg = intdiv($v['open'] + $v['close'], 2);
            if ($net === 0 && $cost === 0 && $avg === 0) {
                continue;
            }
            $turn = $avg > 0 ? $cost / $avg : null;
            $rows[] = ['item' => $item, 'qty' => $s ? InventoryService::milli((string) $s->qty) : 0, 'sales' => $net, 'cost' => $cost, 'margin' => $net - $cost,
                'margin_pct' => $net ? ($net - $cost) * 100 / $net : null, 'open' => $v['open'], 'close' => $v['close'], 'avg' => $avg,
                'turnover' => $turn, 'days' => $turn ? $days / $turn : null];
            $tot['sales'] += $net;
            $tot['cost'] += $cost;
            $tot['margin'] += $net - $cost;
            $tot['avg'] += $avg;
        }
        $tot['margin_pct'] = $tot['sales'] ? $tot['margin'] * 100 / $tot['sales'] : null;
        $tot['turnover'] = $tot['avg'] > 0 ? $tot['cost'] / $tot['avg'] : null;
        $tot['days'] = $tot['turnover'] ? $days / $tot['turnover'] : null;

        return ['rows' => $rows, 'totals' => $tot, 'period_days' => $days];
    }

    /** Per customer: sales, returns, net sales, cost of goods and margin (before VAT). */
    public function customerProfit(Company $company, string $from, string $to, ?int $branchId = null): array
    {
        $sales = $this->salesBy($company, $from, $to, 'i.party_id', $branchId);
        $rows = [];
        $tot = ['sales' => 0, 'returns' => 0, 'net' => 0, 'cost' => 0, 'margin' => 0];
        foreach (Party::whereIn('id', $sales->keys())->orderBy('code')->get() as $p) {
            $s = $sales[$p->id];
            $gross = Money::toCents((string) $s->sales);
            $ret = Money::toCents((string) $s->returns);
            $cost = Money::toCents((string) $s->cost);
            $net = $gross - $ret;
            $rows[] = ['party' => $p, 'sales' => $gross, 'returns' => $ret, 'net' => $net, 'cost' => $cost, 'margin' => $net - $cost, 'margin_pct' => $net ? ($net - $cost) * 100 / $net : null];
            foreach (['sales' => $gross, 'returns' => $ret, 'net' => $net, 'cost' => $cost, 'margin' => $net - $cost] as $k => $v) {
                $tot[$k] += $v;
            }
        }
        usort($rows, fn ($a, $b) => $b['margin'] <=> $a['margin']);
        $tot['margin_pct'] = $tot['net'] ? $tot['margin'] * 100 / $tot['net'] : null;

        return ['rows' => $rows, 'totals' => $tot];
    }

    /** Per customer: balance, overdue, credit limit and its use, oldest open invoice, last collection. */
    public function customerCredit(Company $company, string $asOf, ?int $branchId = null): array
    {
        $aging = $this->reports->aging($company, 'customer', $asOf, $branchId);
        $as = Carbon::parse($asOf);
        $receipts = DB::table('vouchers')->where('company_id', $company->id)->where('type', 'receipt')->where('status', 'posted')
            ->whereNotNull('party_id')->where('date', '<=', $asOf)->orderBy('date')->orderBy('id')
            ->get(['party_id', 'date', 'amount', 'tax_amount'])->keyBy('party_id'); // last one per party wins
        $rows = [];
        $tot = ['balance' => 0, 'overdue' => 0, 'limit' => 0];
        foreach ($aging['rows'] as $r) {
            $p = $r['party'];
            $overdue = $r['total'] - $r['current'] - $r['unapplied'];
            $limit = Money::toCents((string) $p->credit_limit);
            $oldest = collect($r['invoices'])->sortBy('date')->first();
            $last = $receipts[$p->id] ?? null;
            $rows[] = ['party' => $p, 'balance' => $r['total'], 'overdue' => $overdue, 'limit' => $limit,
                'use' => $limit > 0 ? $r['total'] * 100 / $limit : null, 'over' => $limit > 0 && $r['total'] > $limit,
                'oldest' => $oldest, 'oldest_days' => $oldest ? (int) Carbon::parse($oldest['date'])->diffInDays($as) : null,
                'last_date' => $last?->date, 'last_amount' => $last ? Money::toCents((string) $last->amount) + Money::toCents((string) $last->tax_amount) : 0];
            $tot['balance'] += $r['total'];
            $tot['overdue'] += $overdue;
            $tot['limit'] += $limit;
        }

        return ['rows' => $rows, 'totals' => $tot];
    }

    /** Open supplier bills by due date: already overdue at $from, then due between $from and $to. */
    public function supplierDues(Company $company, string $from, string $to, ?int $branchId = null): array
    {
        $bills = Invoice::with('party')->where('company_id', $company->id)->where('status', 'posted')->where('payment', 'credit')
            ->where('kind', 'purchase')->where('date', '<=', $to)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()->map(fn (Invoice $i) => ['invoice' => $i, 'open' => $i->openCents(), 'due' => ($i->due_date ?? $i->date)->toDateString()])
            ->filter(fn ($r) => $r['open'] > 0 && $r['due'] <= $to)->sortBy('due')->values();
        $f = Carbon::parse($from);
        $rows = $bills->map(fn ($r) => $r + ['days' => (int) $f->diffInDays(Carbon::parse($r['due']), false), 'week' => $r['due'] < $from ? null : Carbon::parse($r['due'])->startOfWeek(Carbon::SATURDAY)->toDateString()])->all();
        $weeks = [];
        foreach ($rows as $r) {
            $k = $r['week'] ?? 'overdue';
            $weeks[$k] ??= ['count' => 0, 'amount' => 0];
            $weeks[$k]['count']++;
            $weeks[$k]['amount'] += $r['open'];
        }
        ksort($weeks); // 'overdue' sorts after the dates; moved first below
        if (isset($weeks['overdue'])) {
            $weeks = ['overdue' => $weeks['overdue']] + $weeks;
        }

        return ['rows' => $rows, 'weeks' => $weeks, 'total' => array_sum(array_column($rows, 'open'))];
    }

    /** Inventory accounts: each item's own account or the company's inventory account. @return array<int, Account> */
    private function inventoryAccounts(Company $company): array
    {
        $ids = DB::table('items')->where('company_id', $company->id)->where('type', 'stock')->whereNotNull('inventory_account_id')->distinct()->pluck('inventory_account_id')->all();
        if ($sys = $company->systemAccount('inventory')) {
            $ids[] = $sys->id;
        }

        return Account::whereIn('id', array_unique($ids))->orderBy('code')->get()->keyBy('id')->all();
    }

    /** Stock value by inventory account (and warehouse) at a date. @return array<int, array<int, int>> account => warehouse => fils */
    private function stockByAccount(Company $company, string $asOf): array
    {
        $sys = $company->systemAccount('inventory')?->id;
        $out = [];
        foreach (DB::table('stock_moves as m')->join('items as i', 'i.id', '=', 'm.item_id')->where('m.company_id', $company->id)->where('m.date', '<=', $asOf)
            ->groupBy('i.inventory_account_id', 'm.warehouse_id')->selectRaw('i.inventory_account_id acc, m.warehouse_id wh, SUM(m.value) v')->get() as $r) {
            $acc = $r->acc ?? $sys ?? 0;
            $out[$acc][$r->wh] = ($out[$acc][$r->wh] ?? 0) + Money::toCents((string) $r->v);
        }

        return $out;
    }

    /**
     * Stock ledger value against the inventory accounts in the ledger, at the start and end of the period,
     * with the movements that explain a difference: ledger lines with no stock movement behind them,
     * and valued stock movements with no entry.
     */
    public function inventoryVsLedger(Company $company, string $from, string $to): array
    {
        $accounts = $this->inventoryAccounts($company);
        $openStock = $this->stockByAccount($company, self::dayBefore($from));
        $closeStock = $this->stockByAccount($company, $to);
        $openGl = $this->reports->sums($company, null, self::dayBefore($from));
        $closeGl = $this->reports->sums($company, null, $to);
        $rows = [];
        $tot = ['open_stock' => 0, 'open_gl' => 0, 'close_stock' => 0, 'close_gl' => 0];
        foreach ($accounts as $id => $a) {
            $r = ['account' => $a,
                'open_stock' => array_sum($openStock[$id] ?? []), 'open_gl' => ($openGl[$id]['d'] ?? 0) - ($openGl[$id]['c'] ?? 0),
                'close_stock' => array_sum($closeStock[$id] ?? []), 'close_gl' => ($closeGl[$id]['d'] ?? 0) - ($closeGl[$id]['c'] ?? 0)];
            $rows[] = $r;
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
            }
        }
        $warehouses = \App\Models\Warehouse::where('company_id', $company->id)->orderBy('code')->get()->mapWithKeys(fn ($w) => [$w->id => $w->name]);
        $byWarehouse = [];
        foreach ($closeStock as $acc => $whs) {
            foreach ($whs as $wh => $v) {
                if ($v !== 0) {
                    $byWarehouse[] = ['account' => $accounts[$acc] ?? null, 'warehouse' => $warehouses[$wh] ?? '—', 'value' => $v];
                }
            }
        }
        $stockEntries = DB::table('stock_moves')->where('company_id', $company->id)->whereNotNull('journal_entry_id')->distinct()->pluck('journal_entry_id');
        $ledgerOnly = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $company->id)->whereIn('e.status', ['posted', 'reversed'])->whereBetween('e.date', [$from, $to])
            ->whereIn('l.account_id', array_keys($accounts))->whereNotIn('e.id', $stockEntries)
            ->orderBy('e.date')->orderBy('e.id')->get(['e.id', 'e.number', 'e.date', 'e.description', 'l.account_id', 'l.debit', 'l.credit']);
        $stockOnly = DB::table('stock_moves as m')->join('items as i', 'i.id', '=', 'm.item_id')
            ->leftJoin('stock_documents as d', fn ($j) => $j->on('d.id', '=', 'm.source_id')->where('m.source_type', self::documentClass()))
            ->where('m.company_id', $company->id)->whereBetween('m.date', [$from, $to])->whereNull('m.journal_entry_id')->where('m.value', '!=', 0)
            ->where(fn ($q) => $q->whereNull('d.type')->orWhere('d.type', '!=', 'transfer')) // transfers move value between warehouses only
            ->orderBy('m.date')->get(['m.date', 'm.description', 'i.code', 'i.name_ar', 'm.value']);

        return ['rows' => $rows, 'totals' => $tot, 'warehouses' => $byWarehouse, 'ledger_only' => $ledgerOnly, 'stock_only' => $stockOnly, 'periodic' => $company->isPeriodic()];
    }

    /**
     * Customer and supplier sub-ledgers against their control accounts: the control account balance,
     * the total of the parties under it, and the lines that make them differ.
     */
    public function partiesVsControl(Company $company, string $asOf): array
    {
        $controls = Account::whereIn('id', Party::where('company_id', $company->id)->distinct()->pluck('account_id'))->orderBy('code')->get()->keyBy('id');
        $gl = $this->reports->sums($company, null, $asOf);
        $base = fn () => DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $company->id)->whereIn('e.status', ['posted', 'reversed'])->where('e.date', '<=', $asOf);
        $sub = $base()->join('parties as p', 'p.id', '=', 'l.party_id')->groupBy('p.account_id')
            ->selectRaw('p.account_id acc, COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c, COUNT(DISTINCT l.party_id) n')->get()->keyBy('acc');
        $rows = [];
        foreach ($controls as $id => $a) {
            $s = $sub[$id] ?? null;
            $rows[] = ['account' => $a, 'gl' => ($gl[$id]['d'] ?? 0) - ($gl[$id]['c'] ?? 0),
                'parties' => $s ? Money::toCents((string) $s->d) - Money::toCents((string) $s->c) : 0, 'count' => $s->n ?? 0];
        }
        $noParty = $base()->whereIn('l.account_id', $controls->keys())->whereNull('l.party_id')->orderBy('e.date')
            ->get(['e.id', 'e.number', 'e.date', 'e.description', 'l.account_id', 'l.debit', 'l.credit']);
        $elsewhere = $base()->join('parties as p', 'p.id', '=', 'l.party_id')->whereColumn('l.account_id', '!=', 'p.account_id')->orderBy('e.date')
            ->get(['e.id', 'e.number', 'e.date', 'e.description', 'l.account_id', 'p.code', 'p.name_ar', 'l.debit', 'l.credit']);

        return ['rows' => $rows, 'no_party' => $noParty, 'elsewhere' => $elsewhere, 'accounts' => Account::whereIn('id', $noParty->pluck('account_id')->merge($elsewhere->pluck('account_id'))->merge($controls->keys()))->get()->keyBy('id')];
    }

    /** VAT on posted invoices (sales less returns, purchases less returns) between two dates. */
    private function invoiceVat(Company $company, string $from, string $to): int
    {
        $r = DB::table('invoices')->where('company_id', $company->id)->where('status', 'posted')->whereBetween('date', [$from, $to])
            ->selectRaw("SUM(CASE kind WHEN 'sale' THEN 1 WHEN 'purchase_return' THEN 1 WHEN 'sale_return' THEN -1 WHEN 'purchase' THEN -1 ELSE 0 END * tax_total * COALESCE(NULLIF(fx_rate, 0), 1)) v")->value('v');

        return Money::toCents((string) ($r ?? 0));
    }

    /**
     * Each dashboard figure with its definition, period, whether it includes VAT, and the same
     * figure worked out from another report, so a difference shows at once.
     */
    public function dashboardCheck(Company $company, string $today): array
    {
        $t = Carbon::parse($today);
        $today = $t->toDateString();
        [$mFrom, $mTo] = [$t->copy()->startOfMonth()->toDateString(), $t->copy()->endOfMonth()->toDateString()];
        [$qFrom, $qTo] = [$t->copy()->firstOfQuarter()->toDateString(), $t->copy()->lastOfQuarter()->toDateString()];
        $sums = $this->reports->sums($company, null, $today);
        $cashIds = Account::where('company_id', $company->id)->where(fn ($q) => $q->where('is_cash', true)->orWhere('is_bank', true))->pluck('id');
        $liquid = $cashIds->sum(fn ($id) => ($sums[$id]['d'] ?? 0) - ($sums[$id]['c'] ?? 0));
        $fyStart = $company->currentFiscalYear()?->start_date->toDateString() ?? $t->copy()->startOfYear()->toDateString();
        $cashReport = $this->reports->cashMovement($company, min($fyStart, $today), $today)['totals']['closing'];
        $is = $this->reports->incomeStatement($company, $mFrom, $mTo);
        $sales = $this->salesBy($company, $mFrom, $mTo, 'i.company_id')->first();
        $salesNet = $sales ? Money::toCents((string) $sales->sales) - Money::toCents((string) $sales->returns) : 0;
        $vat = $this->reports->vat201($company, $qFrom, $qTo);
        $party = fn (string $type) => (int) Party::where('company_id', $company->id)->where('type', $type)->whereNull('parent_id')->get()->sum(fn ($p) => $p->balance($today));
        $control = function (string $type) use ($company, $sums) {
            return (int) Party::where('company_id', $company->id)->where('type', $type)->distinct()->pluck('account_id')
                ->sum(fn ($id) => ($sums[$id]['d'] ?? 0) - ($sums[$id]['c'] ?? 0));
        };
        $period = fn ($a, $b) => $a === $b ? $a : $a.' → '.$b;

        return [
            ['kpi' => __('Cash & bank'), 'definition' => __('Balance of every cash box and bank account in the ledger'), 'period' => __('As of').' '.$today, 'vat' => __('Not applicable'),
                'dashboard' => $liquid, 'report' => $cashReport, 'report_name' => __('Cash movement'), 'url' => \App\Filament\Admin\Pages\CashMovement::getUrl(['from' => min($fyStart, $today), 'to' => $today], tenant: $company)],
            ['kpi' => __('Revenue this month'), 'definition' => __('Revenue accounts in the ledger (all revenue, not only invoices)'), 'period' => $period($mFrom, $mTo), 'vat' => __('Excludes VAT'),
                'dashboard' => $is['totals']['revenue'], 'report' => $salesNet, 'report_name' => __('Sales invoices less returns'), 'url' => \App\Filament\Admin\Pages\SalesByCustomer::getUrl(['from' => $mFrom, 'to' => $mTo], tenant: $company)],
            ['kpi' => __('Net profit'), 'definition' => __('Revenue less cost of sales and expenses'), 'period' => $period($mFrom, $mTo), 'vat' => __('Excludes VAT'),
                'dashboard' => $is['net'], 'report' => $is['net'], 'report_name' => __('Income statement'), 'url' => \App\Filament\Admin\Pages\IncomeStatement::getUrl(['from' => $mFrom, 'to' => $mTo], tenant: $company)],
            ['kpi' => __('VAT due this quarter'), 'definition' => __('Output VAT less recoverable input VAT (VAT return box 14)'), 'period' => $period($qFrom, $qTo), 'vat' => __('VAT only'),
                'dashboard' => $vat['14']['vat'] * ($vat['14']['refundable'] ? -1 : 1), 'report' => $this->invoiceVat($company, $qFrom, $qTo), 'report_name' => __('VAT on posted invoices'), 'url' => \App\Filament\Admin\Pages\VatReturn::getUrl(['from' => $qFrom, 'to' => $qTo], tenant: $company)],
            ['kpi' => __('Customer balances'), 'definition' => __('Total of every customer balance (dashboard tab)'), 'period' => __('As of').' '.$today, 'vat' => __('Includes VAT'),
                'dashboard' => $party('customer'), 'report' => $control('customer'), 'report_name' => __('Customer control accounts'), 'url' => \App\Filament\Admin\Pages\PartyControlReconciliation::getUrl(['to' => $today], tenant: $company)],
            ['kpi' => __('Supplier balances'), 'definition' => __('Total of every supplier balance (dashboard tab)'), 'period' => __('As of').' '.$today, 'vat' => __('Includes VAT'),
                'dashboard' => -$party('supplier'), 'report' => -$control('supplier'), 'report_name' => __('Supplier control accounts'), 'url' => \App\Filament\Admin\Pages\PartyControlReconciliation::getUrl(['to' => $today], tenant: $company)],
        ];
    }
}
