<?php

namespace App\Console\Commands;

use App\Services\System\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wipes the system back to zero while keeping the companies and their chart of accounts.
 * A full backup is taken first (Configuration > Backups, tag "before-reset"), so the wipe can be undone.
 */
class ResetData extends Command
{
    protected $signature = 'app:reset-data
        {--keep-masters : Also keep customers, suppliers, items and employees (with zero balances)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete all transactions and data, keeping companies, chart of accounts, users and settings';

    /** Kept always: companies and their set-up, chart of accounts, users and access, system tables. */
    public const KEEP = [
        'companies', 'branches', 'branch_user', 'warehouses', 'company_documents', 'company_user',
        'accounts', 'tax_codes', 'cost_centers', 'asset_categories', 'fiscal_years', 'fiscal_periods',
        'users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
        'migrations', 'sessions', 'login_logs', 'password_reset_tokens', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
    ];

    /** Kept with --keep-masters. */
    public const MASTERS = ['parties', 'items', 'item_units', 'employees', 'vehicles'];

    public function handle(BackupService $backups): int
    {
        $keep = array_merge(self::KEEP, $this->option('keep-masters') ? self::MASTERS : []);
        $tables = collect(Schema::getTableListing(DB::connection()->getDatabaseName(), false))
            ->unique()->reject(fn ($t) => in_array($t, $keep, true))->values();

        $this->warn('These tables will be emptied: '.$tables->implode(', '));
        $this->info('Kept: '.implode(', ', $keep));
        if (! $this->option('force') && ! $this->confirm('Delete this data now? A backup is taken first.')) {
            return self::FAILURE;
        }

        try {
            $name = $backups->create('before-reset', __('Before resetting the system'));
        } catch (\Throwable $e) {
            $this->error('Backup failed, nothing was deleted: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info('Backup written: storage/app/backups/'.$name);

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($tables as $t) {
                DB::table($t)->truncate();
            }
            // nothing is closed any more: the closing entries are gone
            DB::table('fiscal_years')->update(['status' => 'open', 'closing_entry_id' => null]);
            DB::table('fiscal_periods')->update(['status' => 'open', 'closed_by' => null, 'closed_at' => null]);
            if ($this->option('keep-masters')) {
                DB::table('items')->update(['qty_on_hand' => 0, 'avg_cost' => 0, 'stock_value' => 0]);
                DB::table('employees')->update(['status' => 'active', 'left_date' => null]);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        app('cache')->flush();

        $this->info('Done. '.$tables->count().' tables emptied. To undo, restore '.$name.' from Configuration > Backups.');

        return self::SUCCESS;
    }
}
