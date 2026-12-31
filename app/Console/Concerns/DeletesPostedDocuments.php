<?php

namespace App\Console\Concerns;

use App\Models\JournalEntry;
use App\Services\System\BackupService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Shared by the commands that clear test documents before real use, together with their journal entries. */
trait DeletesPostedDocuments
{
    /** The given entries, and the reversals of any of them. */
    private function withReversals(Collection $entries): Collection
    {
        return $entries->merge(DB::table('journal_entries')->whereIn('reverses_id', $entries)->pluck('id'))->unique()->values();
    }

    private function inClosedPeriod(Collection $entries): bool
    {
        return DB::table('journal_entries as e')->join('fiscal_periods as p', fn ($j) => $j->on('p.company_id', '=', 'e.company_id')->on('p.start_date', '<=', 'e.date')->on('p.end_date', '>=', 'e.date'))
            ->whereIn('e.id', $entries)->where('p.status', '!=', 'open')->exists();
    }

    private function matchedToBank(Collection $entries): bool
    {
        return DB::table('bank_statement_lines')->whereIn('journal_line_id', DB::table('journal_lines')->whereIn('journal_entry_id', $entries)->select('id'))->exists();
    }

    private function removeEntries(Collection $entries): void
    {
        DB::table('journal_entries')->whereIn('id', $entries)->update(['reverses_id' => null, 'reversed_by_id' => null]);
        DB::table('journal_entries')->whereIn('id', $entries)->delete();
        $this->removeNotes((new JournalEntry)->getMorphClass(), $entries);
    }

    private function removeNotes(string $type, Collection $ids): void
    {
        DB::table('record_notes')->where('notable_type', $type)->whereIn('notable_id', $ids)->delete();
        DB::table('attachments')->where('attachable_type', $type)->whereIn('attachable_id', $ids)->delete();
    }

    /** Backup first, then the deletion in one transaction: all or nothing. */
    private function backupThen(BackupService $backups, string $note, \Closure $delete): int
    {
        try {
            $name = $backups->create('before-reset', $note);
        } catch (\Throwable $e) {
            $this->error('Backup failed, nothing was deleted: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info('Backup written: storage/app/backups/'.$name);
        try {
            DB::transaction($delete);
        } catch (\Throwable $e) {
            $this->error('Failed, nothing was deleted: '.$e->getMessage());

            return self::FAILURE;
        }
        app('cache')->flush();
        $this->info('Done. To undo, restore '.$name.' from Configuration > Backups.');

        return self::SUCCESS;
    }
}
