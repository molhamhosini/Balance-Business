<?php

namespace App\Console\Commands;

use App\Console\Concerns\DeletesPostedDocuments;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\System\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes every invoice and return (test data before real use) with its journal entries, stock moves and
 * payment links, and restarts the invoice numbers. Everything else stays: customers, suppliers, items,
 * vouchers, manual entries, quotations and purchase orders. A full backup is taken first.
 */
class DeleteInvoices extends Command
{
    use DeletesPostedDocuments;

    protected $signature = 'app:delete-invoices
        {--only= : sales or purchases (default: both)}
        {--company= : Only this company (its id)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete all sales and purchase invoices with their entries and stock moves';

    private const KINDS = ['sales' => ['sale', 'sale_return'], 'purchases' => ['purchase', 'purchase_return']];

    /** Number sequences of each side. */
    private const SEQUENCES = ['sales' => ['INV', 'CN'], 'purchases' => ['BILL', 'DN', 'SINV']];

    public function handle(BackupService $backups): int
    {
        $only = $this->option('only');
        if ($only !== null && ! isset(self::KINDS[$only])) {
            $this->error('--only must be sales or purchases.');

            return self::FAILURE;
        }
        $sides = $only ? [$only] : array_keys(self::KINDS);
        $companies = Company::query()->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get();
        $invoices = fn (Company $c) => DB::table('invoices')->where('company_id', $c->id)->whereIn('kind', array_merge(...array_map(fn ($s) => self::KINDS[$s], $sides)));

        $rows = $companies->map(fn (Company $c) => [
            $c->id, $c->name_en ?: $c->name_ar,
            $invoices($c)->whereIn('kind', self::KINDS['sales'])->count(), $invoices($c)->whereIn('kind', self::KINDS['purchases'])->count(),
            DB::table('allocations')->whereIn('invoice_id', $invoices($c)->select('id'))->whereNotNull('voucher_id')->distinct()->count('voucher_id'),
        ]);
        $this->table(['Id', 'Company', 'Sales', 'Purchases', 'Payments linked (kept)'], $rows->all());
        if ($rows->sum(fn ($r) => $r[2] + $r[3]) === 0) {
            $this->info('No invoices to delete.');

            return self::SUCCESS;
        }
        foreach ($companies as $c) {
            if ($why = $this->blocker($invoices($c)->pluck('id'))) {
                $this->error(($c->name_en ?: $c->name_ar).': '.$why.' Nothing was deleted.');

                return self::FAILURE;
            }
        }
        if (! $this->option('force') && ! $this->confirm('Delete these invoices with their entries and stock moves? A backup is taken first.')) {
            return self::FAILURE;
        }

        return $this->backupThen($backups, __('Before deleting the invoices'), function () use ($companies, $invoices, $sides) {
            foreach ($companies as $c) {
                $this->wipe($c, $invoices($c)->pluck('id'), $sides);
            }
        });
    }

    /** Entries of the invoices: their own, the settlement write-offs, and the reversals of either. */
    private function entries(Collection $ids): Collection
    {
        $own = DB::table('journal_entries')->where('source_type', (new Invoice)->getMorphClass())->whereIn('source_id', $ids)->pluck('id')
            ->merge(DB::table('invoices')->whereIn('id', $ids)->whereNotNull('journal_entry_id')->pluck('journal_entry_id'))
            ->merge(DB::table('allocations')->whereIn('invoice_id', $ids)->whereNotNull('journal_entry_id')->pluck('journal_entry_id'));

        return $this->withReversals($own);
    }

    private function blocker(Collection $ids): ?string
    {
        $entries = $this->entries($ids);

        return match (true) {
            DB::table('invoices')->whereIn('id', $ids)->whereIn('einvoice_status', ['sent', 'accepted'])->exists() => 'some invoices were sent electronically.',
            $this->inClosedPeriod($entries) => 'some invoices are in a closed period. Reopen it first.',
            $this->matchedToBank($entries) => 'some invoices are matched to a bank statement.',
            DB::table('stock_document_lines')->whereIn('invoice_id', $ids)->exists() => 'some invoices are used in a landed cost document.',
            default => null,
        };
    }

    private function wipe(Company $c, Collection $ids, array $sides): void
    {
        if ($ids->isEmpty()) {
            return;
        }
        $morph = (new Invoice)->getMorphClass();
        $entries = $this->entries($ids);
        $moves = DB::table('stock_moves')->where('source_type', $morph)->whereIn('source_id', $ids);
        $items = (clone $moves)->distinct()->pluck('item_id');
        $lots = (clone $moves)->whereNotNull('lot_id')->distinct()->pluck('lot_id');
        $quotations = DB::table('invoices')->whereIn('id', $ids)->whereNotNull('quotation_id')->pluck('quotation_id');

        DB::table('allocations')->whereIn('invoice_id', $ids)->orWhereIn('credit_invoice_id', $ids)->delete();
        // Draft vouchers planned to settle these invoices keep only what is left.
        foreach (DB::table('vouchers')->where('company_id', $c->id)->whereNotNull('planned_allocations')->get(['id', 'planned_allocations']) as $v) {
            $plan = (array) json_decode($v->planned_allocations, true);
            $left = array_values(array_filter($plan, fn ($p) => ! $ids->contains((int) ($p['invoice_id'] ?? 0))));
            if (count($left) !== count($plan)) {
                DB::table('vouchers')->where('id', $v->id)->update(['planned_allocations' => $left ? json_encode($left) : null]);
            }
        }
        $moves->delete();
        DB::table('invoices')->whereIn('id', $ids)->update(['original_invoice_id' => null, 'journal_entry_id' => null]);
        DB::table('invoices')->whereIn('id', $ids)->delete(); // the lines go with them
        DB::table('invoices')->whereIn('id', $quotations)->where('status', 'converted')->update(['status' => 'sent']);
        $this->removeEntries($entries);
        $this->removeNotes($morph, $ids);
        DB::table('stock_lots')->whereIn('id', $lots)
            ->whereNotExists(fn ($q) => $q->from('stock_moves')->whereColumn('lot_id', 'stock_lots.id'))
            ->whereNotExists(fn ($q) => $q->from('stock_document_lines')->whereColumn('lot_id', 'stock_lots.id'))
            ->whereNotExists(fn ($q) => $q->from('invoice_lines')->whereColumn('lot_id', 'stock_lots.id'))->delete();
        foreach ($items as $id) {
            $this->rebuildStock($id);
        }
        DB::table('document_sequences')->where('company_id', $c->id)->whereIn('doc_type', array_merge(...array_map(fn ($s) => self::SEQUENCES[$s], $sides)))->delete();
        AuditLog::record('deleted', $c, ['invoices' => $ids->count(), 'entries' => $entries->count()], null, 'app:delete-invoices', $c->id);
        $this->line(($c->name_en ?: $c->name_ar).': '.$ids->count().' invoices and '.$entries->count().' entries deleted.');
    }

    /** Quantity, value and average cost of an item from the moves that remain. */
    private function rebuildStock(int $itemId): void
    {
        $qty = $value = $avg = 0.0;
        foreach (DB::table('stock_moves')->where('item_id', $itemId)->orderBy('id')->get(['id', 'quantity', 'value']) as $m) {
            $qty = round($qty + (float) $m->quantity, 3);
            $value = round($value + (float) $m->value, 2);
            $avg = $qty > 0 ? round($value / $qty, 6) : $avg;
            DB::table('stock_moves')->where('id', $m->id)->update(['qty_after' => $qty, 'avg_cost_after' => $avg]);
        }
        if ($qty < 0) {
            throw new \RuntimeException('the stock of item '.DB::table('items')->where('id', $itemId)->value('code').' would become negative. Delete sales and purchases together, or cancel its stock documents first.');
        }
        DB::table('items')->where('id', $itemId)->update(['qty_on_hand' => $qty, 'stock_value' => $value, 'avg_cost' => $avg]);
    }
}
