<?php

use App\Models\Voucher;
use App\Services\Accounting\BankingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cheque returns posted before this change were plain "Cheque … — RV-…" entries. Give them the
 * reversing-entry description and link them to the voucher entry they reverse, so the statement
 * and the ledger read the same as new returns. Amounts and accounts are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $morph = (new Voucher)->getMorphClass();
        $logs = DB::table('audit_logs')->where('action', 'cheque_returned')->where('auditable_type', $morph)->get(['auditable_id', 'after', 'reason']);
        foreach ($logs as $log) {
            $number = json_decode((string) $log->after, true)['entry'] ?? null;
            $v = Voucher::with('journalEntry')->find($log->auditable_id);
            if (! $number || ! $v) {
                continue;
            }
            $original = $v->journalEntry;
            $desc = BankingService::returnDescription($v, $original?->number, $log->reason);
            $entryId = DB::table('journal_entries')->where('source_type', $morph)->where('source_id', $v->id)->where('number', $number)->whereNull('reverses_id')->value('id');
            if (! $entryId) {
                continue;
            }
            DB::table('journal_entries')->where('id', $entryId)->update(['description' => $desc, 'reference' => $original?->number ?? $v->cheque_number, 'reverses_id' => $original?->id]);
            DB::table('journal_lines')->where('journal_entry_id', $entryId)->update(['description' => $desc]);
        }
    }

    public function down(): void
    {
        // Descriptions only; nothing to undo.
    }
};
