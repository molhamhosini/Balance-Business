<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each user's signature and each company's stamp, printed on the invoices the user issues. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('signature_path')->nullable()->after('name_en'));
        Schema::table('companies', fn (Blueprint $t) => $t->string('stamp_path')->nullable()->after('logo_path'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('signature_path'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('stamp_path'));
    }
};
