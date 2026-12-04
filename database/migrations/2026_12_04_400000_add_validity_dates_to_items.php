<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Item card: validity start and end dates next to the shelf life (defaults for lots received without dates). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $t) {
            $t->date('validity_start_date')->nullable()->after('shelf_life_days');
            $t->date('validity_end_date')->nullable()->after('validity_start_date');
        });
    }

    public function down(): void
    {
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['validity_start_date', 'validity_end_date']));
    }
};
