<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A customer/supplier can be a main account with branches; invoices go to the branches only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $t) {
            $t->boolean('has_branches')->default(false)->after('type');
            $t->foreignId('parent_id')->nullable()->after('has_branches')->constrained('parties')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('parties', function (Blueprint $t) {
            $t->dropConstrainedForeignId('parent_id');
            $t->dropColumn('has_branches');
        });
    }
};
