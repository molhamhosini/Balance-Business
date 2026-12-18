<?php

use App\Support\Perm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Government relations (PRO) and vehicles: employees with their official documents and expiry dates,
 * company vehicles, and the fines and government fees paid for them (paid through a payment voucher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 20);
            $t->foreignId('party_id')->nullable()->constrained()->nullOnDelete()->comment('sub-ledger under employee receivables; empty until an accountant approves it');
            $t->string('name_ar');
            $t->string('name_en')->nullable();
            $t->string('nationality', 60)->nullable();
            $t->string('job_title', 100)->nullable();
            $t->string('phone', 30)->nullable();
            $t->date('hire_date')->nullable();
            $t->string('status', 10)->default('active')->comment('active|left');
            $t->date('left_date')->nullable();
            $t->string('passport_no', 30)->nullable();
            $t->date('passport_expiry')->nullable();
            $t->string('emirates_id_no', 30)->nullable();
            $t->date('emirates_id_expiry')->nullable();
            $t->string('residency_no', 30)->nullable()->comment('visa / UID file number');
            $t->date('residency_expiry')->nullable();
            $t->string('work_permit_no', 30)->nullable();
            $t->date('work_permit_expiry')->nullable();
            $t->string('contract_type', 12)->nullable()->comment('limited|unlimited');
            $t->string('contract_no', 30)->nullable();
            $t->date('contract_start')->nullable();
            $t->date('contract_end')->nullable();
            $t->string('insurance_no', 40)->nullable();
            $t->date('insurance_expiry')->nullable();
            $t->string('driving_license_no', 30)->nullable();
            $t->date('driving_license_expiry')->nullable();
            $t->json('files')->nullable()->comment('document key => private file path');
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });

        Schema::create('vehicles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('plate_no', 20);
            $t->string('plate_emirate', 3)->default('AUH');
            $t->string('plate_code', 10)->nullable();
            $t->string('kind', 60)->nullable()->comment('e.g. refrigerated truck, pickup, car');
            $t->string('make', 60)->nullable();
            $t->string('model', 60)->nullable();
            $t->unsignedSmallInteger('year')->nullable();
            $t->string('color', 30)->nullable();
            $t->string('chassis_no', 40)->nullable();
            $t->foreignId('driver_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $t->string('registration_no', 30)->nullable()->comment('traffic file / mulkiya number');
            $t->date('registration_expiry')->nullable();
            $t->string('insurance_company', 100)->nullable();
            $t->string('insurance_policy_no', 40)->nullable();
            $t->date('insurance_expiry')->nullable();
            $t->string('status', 10)->default('active')->comment('active|inactive');
            $t->json('files')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'plate_emirate', 'plate_code', 'plate_no']);
        });

        Schema::create('pro_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 24)->comment('ProCharge::KINDS');
            $t->date('date');
            $t->string('reference_no', 60)->nullable()->comment('fine / receipt / transaction number');
            $t->string('authority', 100)->nullable();
            $t->string('description')->nullable();
            $t->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('amount', 18, 2);
            $t->unsignedSmallInteger('black_points')->nullable();
            $t->string('charged_to', 10)->default('company')->comment('company|employee');
            $t->string('status', 10)->default('unpaid')->comment('unpaid|paid|cancelled');
            $t->date('paid_on')->nullable();
            $t->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete()->comment('payment voucher');
            $t->foreignId('recovery_voucher_id')->nullable()->constrained('vouchers')->nullOnDelete()->comment('receipt from the employee');
            $t->json('files')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'status', 'date']);
        });

        Schema::create('employee_advances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->unsignedSmallInteger('installments')->default(1)->comment('months to repay (salary deductions, phase 2)');
            $t->date('first_deduction')->nullable();
            $t->string('reason')->nullable();
            $t->string('status', 10)->default('unpaid')->comment('unpaid|paid|cancelled');
            $t->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'employee_id']);
        });

        Schema::create('company_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 24)->comment('CompanyDocument::KINDS');
            $t->string('title');
            $t->string('number', 60)->nullable();
            $t->string('issuer', 120)->nullable()->comment('authority or other party');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->unsignedSmallInteger('remind_days')->default(30);
            $t->decimal('value', 18, 2)->nullable()->comment('contract value, rent, fee');
            $t->string('status', 10)->default('active')->comment('active|archived');
            $t->json('files')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'end_date']);
        });

        foreach ([Perm::PRO_VIEW, Perm::PRO_MANAGE] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        foreach (['pro_officer', 'chief_accountant', 'management'] as $r) {
            $role = $r === 'pro_officer' ? Role::findOrCreate($r, 'web') : Role::where('name', $r)->first();
            $role?->givePermissionTo(array_values(array_intersect(Perm::ROLES[$r]['perms'], [Perm::PRO_VIEW, Perm::PRO_MANAGE])));
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        app(\App\Services\Accounting\CompanySetup::class)->upgradeAll(); // adds 1154 employee receivables
    }

    public function down(): void
    {
        Schema::dropIfExists('company_documents');
        Schema::dropIfExists('employee_advances');
        Schema::dropIfExists('pro_charges');
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('employees');
    }
};
