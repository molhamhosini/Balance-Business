<?php

use App\Support\Perm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Phase 2 of government relations: salaries, leaves, payroll runs, end-of-service settlements. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $t) {
            $t->decimal('basic_salary', 12, 2)->default(0)->after('left_date');
            $t->decimal('housing_allowance', 12, 2)->default(0)->after('basic_salary');
            $t->decimal('transport_allowance', 12, 2)->default(0)->after('housing_allowance');
            $t->decimal('other_allowance', 12, 2)->default(0)->after('transport_allowance');
            $t->unsignedTinyInteger('annual_leave_days')->default(30)->after('other_allowance');
            $t->date('leave_balance_date')->nullable()->after('annual_leave_days')->comment('Annual leave balance carried over at this date');
            $t->decimal('leave_balance_days', 6, 2)->nullable()->after('leave_balance_date');
            $t->string('ticket_entitlement', 10)->default('none')->after('annual_leave_days')->comment('none|yearly|biennial');
            $t->decimal('ticket_amount', 12, 2)->default(0)->after('ticket_entitlement');
            $t->string('salary_method', 10)->default('bank')->after('ticket_amount')->comment('bank|cash');
            $t->string('bank_name', 100)->nullable()->after('salary_method');
            $t->string('iban', 34)->nullable()->after('bank_name');
            $t->string('bank_routing_code', 12)->nullable()->after('iban')->comment('WPS agent / routing code of the employee bank');
            $t->string('wps_person_id', 20)->nullable()->after('bank_routing_code')->comment('MOHRE personal number (14 digits)');
        });

        Schema::table('companies', function (Blueprint $t) {
            $t->string('mohre_establishment_id', 20)->nullable()->comment('WPS employer id (13 digits)');
            $t->string('wps_bank_routing', 12)->nullable()->comment('Routing code of the bank or exchange that pays salaries');
        });

        Schema::table('employee_advances', function (Blueprint $t) {
            $t->decimal('deducted', 12, 2)->default(0)->after('installments')->comment('Deducted from salaries so far');
        });

        Schema::create('employee_leaves', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('type', 12)->comment('annual|sick|unpaid|maternity|parental|bereavement|hajj|study|other');
            $t->date('start_date');
            $t->date('end_date');
            $t->unsignedSmallInteger('days');
            $t->string('status', 10)->default('requested')->comment('requested|approved|cancelled');
            $t->date('return_date')->nullable();
            $t->boolean('with_ticket')->default(false);
            $t->decimal('ticket_amount', 12, 2)->default(0);
            $t->foreignId('ticket_voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $t->string('reason')->nullable();
            $t->json('files')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'start_date']);
            $t->index(['employee_id', 'status']);
        });

        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete()->comment('null = all branches');
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->string('status', 10)->default('draft')->comment('draft|approved|cancelled');
            $t->boolean('provision_gratuity')->default(true);
            $t->decimal('gross', 14, 2)->default(0);
            $t->decimal('deductions', 14, 2)->default(0);
            $t->decimal('net', 14, 2)->default(0);
            $t->decimal('gratuity_provision', 14, 2)->default(0);
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
            $t->string('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'year', 'month']);
        });

        Schema::create('payroll_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('days')->default(30)->comment('Paid days out of 30');
            $t->unsignedTinyInteger('leave_days')->default(0)->comment('Paid leave days in the month (WPS)');
            $t->decimal('basic', 12, 2)->default(0);
            $t->decimal('allowances', 12, 2)->default(0);
            $t->decimal('overtime', 12, 2)->default(0);
            $t->decimal('additions', 12, 2)->default(0);
            $t->decimal('absence', 12, 2)->default(0)->comment('Unpaid days and days outside the employment');
            $t->decimal('advance_deduction', 12, 2)->default(0);
            $t->decimal('other_deduction', 12, 2)->default(0)->comment('Recovered from the employee account (fines…)');
            $t->decimal('gross', 12, 2)->default(0);
            $t->decimal('net', 12, 2)->default(0);
            $t->json('advance_allocations')->nullable();
            $t->string('notes')->nullable();
            $t->timestamps();
            $t->unique(['payroll_run_id', 'employee_id']);
        });

        Schema::create('employee_settlements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->date('last_day');
            $t->string('reason', 20)->comment('resignation|termination|contract_end|other');
            $t->decimal('service_years', 6, 3)->default(0);
            $t->decimal('basic_salary', 12, 2)->default(0);
            $t->decimal('gratuity', 12, 2)->default(0);
            $t->decimal('leave_days', 6, 2)->default(0);
            $t->decimal('leave_pay', 12, 2)->default(0);
            $t->decimal('salary_due', 12, 2)->default(0)->comment('Unpaid salary of the last month');
            $t->decimal('other_dues', 12, 2)->default(0);
            $t->decimal('deductions', 12, 2)->default(0)->comment('Recovered from the employee account');
            $t->decimal('net', 12, 2)->default(0);
            $t->string('status', 10)->default('draft')->comment('draft|approved|cancelled');
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        foreach ([Perm::PAYROLL_VIEW, Perm::PAYROLL_MANAGE] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        foreach (['chief_accountant', 'management'] as $r) {
            Role::where('name', $r)->first()?->givePermissionTo(array_values(array_intersect(Perm::ROLES[$r]['perms'], [Perm::PAYROLL_VIEW, Perm::PAYROLL_MANAGE])));
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        app(\App\Services\Accounting\CompanySetup::class)->upgradeAll(); // adds 6115 basic salaries, 6116 leave and tickets, payroll bindings
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_settlements');
        Schema::dropIfExists('payroll_lines');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('employee_leaves');
        Schema::table('employee_advances', fn (Blueprint $t) => $t->dropColumn('deducted'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['mohre_establishment_id', 'wps_bank_routing']));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn(['basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance', 'annual_leave_days', 'leave_balance_date', 'leave_balance_days',
            'ticket_entitlement', 'ticket_amount', 'salary_method', 'bank_name', 'iban', 'bank_routing_code', 'wps_person_id']));
    }
};
