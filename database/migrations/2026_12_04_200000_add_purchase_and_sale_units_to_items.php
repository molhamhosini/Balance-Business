<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $t) {
            $t->string('purchase_unit', 20)->nullable()->after('unit')->comment('default unit on purchase documents; null = base unit');
            $t->string('sale_unit', 20)->nullable()->after('purchase_unit')->comment('default unit on sales documents; null = base unit');
        });
    }

    public function down(): void
    {
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['purchase_unit', 'sale_unit']));
    }
};
