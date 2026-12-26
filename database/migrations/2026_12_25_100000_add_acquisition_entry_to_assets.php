<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The journal entry that put a fixed asset on its account (Dr asset account, Cr where it was paid from). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->foreignId('acquisition_entry_id')->nullable()->after('disposal_entry_id')->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('acquisition_entry_id');
        });
    }
};
