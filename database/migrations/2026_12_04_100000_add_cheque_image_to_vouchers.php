<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $t) {
            $t->string('cheque_image_path')->nullable()->after('cheque_due_date');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', fn (Blueprint $t) => $t->dropColumn('cheque_image_path'));
    }
};
