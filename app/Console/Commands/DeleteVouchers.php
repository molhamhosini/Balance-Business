<?php

namespace App\Console\Commands;

use App\Console\Concerns\DeletesPostedDocuments;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Voucher;
use App\Services\System\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes receipt and payment vouchers (test data before real use) with their journal entries and cheque
 * entries. Invoices they settled become unpaid, and fines, fees and advances they paid become unpaid again.
 * A full backup is taken first.
 */
class DeleteVouchers extends Command
{
    use DeletesPostedDocuments;

    protected $signature = 'app:delete-vouchers
        {--only= : cancelled, receipts or payments (default: all)}
        {--company= : Only this company (its id)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete receipt and payment vouchers with their entries';

    private const ONLY = ['cancelled' => ['status', 'cancelled'], 'receipts' => ['type', 'receipt'], 'payments' => ['type', 'payment']];

    public function handle(BackupService $backups): int
    {
        $only = $this->option('only');
        if ($only !== null && ! isset(self::ONLY[$only])) {
            $this->error('--only must be cancelled, receipts or payments.');

            return self::FAILURE;
        }
        $vouchers = DB::table('vouchers as v')->join('companies as c', 'c.id', '=', 'v.company_id')
            ->when($this->option('company'), fn ($q, $id) => $q->where('v.company_id', $id))
            ->when($only, fn ($q) => $q->where('v.'.self::ONLY[$only][0], self::ONLY[$only][1]))
            ->orderBy('v.company_id')->orderBy('v.id')
            ->get(['v.id', 'v.company_id', 'c.name_en', 'c.name_ar', 'v.number', 'v.date', 'v.total', 'v.status']);
        if ($vouchers->isEmpty()) {
            $this->info('Nothing to delete.');

            return self::SUCCESS;
        }
        $this->table(['Company id', 'Company', 'Voucher', 'Date', 'Total', 'Status'],
            $vouchers->map(fn ($v) => [$v->company_id, $v->name_en ?: $v->name_ar, $v->number ?? 'Draft #'.$v->id, $v->date, number_format((float) $v->total, 2), $v->status])->all());

        $entries = $this->entries($vouchers->pluck('id'));
        $why = match (true) {
            $this->inClosedPeriod($entries) => 'Some vouchers are in a closed period. Reopen it first.',
            $this->matchedToBank($entries) => 'Some vouchers are matched to a bank statement.',
            default => null,
        };
        if ($why) {
            $this->error($why.' Nothing was deleted.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Delete these '.$vouchers->count().' vouchers with their entries? A backup is taken first.')) {
            return self::FAILURE;
        }

        return $this->backupThen($backups, __('Before deleting the vouchers'), function () use ($vouchers) {
            foreach ($vouchers->groupBy('company_id') as $companyId => $rows) {
                $this->wipe(Company::findOrFail($companyId), $rows->pluck('id'));
            }
        });
    }

    /** Entries of the vouchers: their own, their cheque's deposit / clearing, and the reversals of either. */
    private function entries(Collection $ids): Collection
    {
        $rows = DB::table('vouchers')->whereIn('id', $ids)->get(['journal_entry_id', 'cheque_entry_id']);

        return $this->withReversals(DB::table('journal_entries')->where('source_type', (new Voucher)->getMorphClass())->whereIn('source_id', $ids)->pluck('id')
            ->merge($rows->pluck('journal_entry_id'))->merge($rows->pluck('cheque_entry_id'))->filter()->unique()->values());
    }

    private function wipe(Company $c, Collection $ids): void
    {
        $entries = $this->entries($ids);
        DB::table('allocations')->whereIn('voucher_id', $ids)->delete();
        // What these vouchers paid is unpaid again; the other links are cleared by the database.
        DB::table('pro_charges')->whereIn('voucher_id', $ids)->where('status', 'paid')->update(['status' => 'unpaid', 'paid_on' => null]);
        DB::table('employee_advances')->whereIn('voucher_id', $ids)->where('status', 'paid')->update(['status' => 'unpaid']);
        DB::table('vouchers')->whereIn('id', $ids)->delete();
        $this->removeEntries($entries);
        $this->removeNotes((new Voucher)->getMorphClass(), $ids);
        $this->rewindNumbers($c->id);
        AuditLog::record('deleted', $c, ['vouchers' => $ids->count(), 'entries' => $entries->count()], null, 'app:delete-vouchers', $c->id);
        $this->line(($c->name_en ?: $c->name_ar).': '.$ids->count().' vouchers and '.$entries->count().' entries deleted.');
    }

    /** The next voucher continues after the highest number still in use. */
    private function rewindNumbers(int $companyId): void
    {
        foreach (DB::table('document_sequences')->where('company_id', $companyId)->whereIn('doc_type', ['RV', 'PV', 'CHQ', 'REV'])->get() as $s) {
            $prefix = $s->doc_type.'-'.$s->year.'-';
            $last = DB::table('journal_entries')->where('company_id', $companyId)->where('number', 'like', $prefix.'%')->pluck('number')
                ->max(fn ($n) => (int) substr($n, strlen($prefix)));
            DB::table('document_sequences')->where('id', $s->id)->update(['last_number' => (int) $last]);
        }
    }
}
