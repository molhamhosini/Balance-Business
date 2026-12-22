<?php

use App\Models\Company;
use App\Models\Employee;
use App\Services\Accounting\CompanySetup;
use App\Services\Pro\ProService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Employees get their own accounts in the chart of accounts: main account 7000 «Employees current accounts»
 * (balance sheet) with a sub-account per approved employee (7001, 7002 …). Employees approved earlier on
 * employee receivables (1154) move to their new account, with their postings and vouchers.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Company::all() as $company) {
            app(CompanySetup::class)->employeeAccounts($company);
            Employee::where('company_id', $company->id)->whereNotNull('party_id')->with('party')->orderBy('code')->get()
                ->each(function (Employee $e) {
                    $party = $e->party;
                    if (! $party || $party->account?->parent?->system_key === 'employee_accounts') {
                        return;
                    }
                    DB::transaction(function () use ($e, $party) {
                        $old = $party->account_id;
                        $account = ProService::createEmployeeAccount($e);
                        DB::table('journal_lines')->where('party_id', $party->id)->where('account_id', $old)->update(['account_id' => $account->id]);
                        DB::table('vouchers')->where('party_id', $party->id)->where('counter_account_id', $old)->update(['counter_account_id' => $account->id]);
                        $party->forceFill(['account_id' => $account->id, 'code' => $account->code])->saveQuietly();
                    });
                });
        }
    }

    public function down(): void {}
};
