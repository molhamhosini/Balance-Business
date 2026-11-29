<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customers / suppliers that are companies keep their trade license: number, dates and a scanned copy. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $t) {
            $t->boolean('is_company')->default(false)->after('name_en');
            $t->string('license_number', 60)->nullable()->after('is_company');
            $t->date('license_issue_date')->nullable()->after('license_number');
            $t->date('license_expiry_date')->nullable()->after('license_issue_date');
            $t->string('license_file')->nullable()->after('license_expiry_date');
            $t->index(['company_id', 'license_expiry_date']);
        });
    }

    public function down(): void
    {
        Schema::table('parties', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'license_expiry_date']);
            $t->dropColumn(['is_company', 'license_number', 'license_issue_date', 'license_expiry_date', 'license_file']);
        });
    }
};
