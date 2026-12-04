<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced inventory: lots / batches with production (or receipt) and expiry dates, processing loss,
 * disassembly / production documents, minimum and reorder levels, and reviewed stock counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $t) {
            $t->boolean('track_lots')->default(false)->after('is_active')->comment('stock kept by lot / batch with dates');
            $t->unsignedInteger('shelf_life_days')->nullable()->after('track_lots')->comment('expiry = production/receipt date + days, when no expiry is entered');
            $t->unsignedInteger('expiry_alert_days')->nullable()->after('shelf_life_days')->comment('warn this many days before expiry (default 7)');
        });

        Schema::create('stock_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->string('lot_no', 60);
            $t->date('production_date')->nullable()->comment('production / receipt date: start of validity');
            $t->date('expiry_date')->nullable();
            $t->foreignId('party_id')->nullable()->constrained('parties')->comment('supplier');
            $t->string('notes')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'item_id', 'lot_no']);
            $t->index(['company_id', 'expiry_date']);
        });

        Schema::table('stock_moves', function (Blueprint $t) {
            $t->foreignId('lot_id')->nullable()->after('warehouse_id')->constrained('stock_lots');
        });

        Schema::table('invoice_lines', function (Blueprint $t) {
            $t->foreignId('lot_id')->nullable()->after('warehouse_id')->constrained('stock_lots')->comment('sale: lot to issue (empty = earliest expiry first)');
            $t->string('lot_no', 60)->nullable()->after('lot_id')->comment('purchase: lot received');
            $t->date('production_date')->nullable()->after('lot_no');
            $t->date('expiry_date')->nullable()->after('production_date');
        });

        Schema::table('stock_documents', function (Blueprint $t) {
            $t->string('loss_treatment', 10)->nullable()->after('allocation')->comment('processing: absorb (raise cost), expense');
            $t->foreignId('reviewed_by')->nullable()->after('posted_by')->constrained('users');
            $t->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });

        Schema::table('stock_document_lines', function (Blueprint $t) {
            $t->string('role', 10)->nullable()->after('item_id')->comment('production: input, output');
            $t->foreignId('lot_id')->nullable()->after('role')->constrained('stock_lots');
            $t->string('lot_no', 60)->nullable()->after('lot_id');
            $t->date('production_date')->nullable()->after('lot_no');
            $t->date('expiry_date')->nullable()->after('production_date');
            $t->decimal('input_quantity', 18, 3)->nullable()->after('quantity')->comment('processing: quantity before (e.g. received weight)');
            $t->decimal('cost_share', 9, 4)->nullable()->after('unit_cost')->comment('production output: % of the cost (empty = by allocation rule)');
            $t->decimal('value', 18, 2)->nullable()->after('cost_share')->comment('value posted for this line');
        });

        Schema::create('stock_levels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->nullable()->constrained()->cascadeOnDelete()->comment('empty = all warehouses together');
            $t->decimal('min_qty', 18, 3)->default(0)->comment('alert / reorder point, base unit');
            $t->decimal('max_qty', 18, 3)->nullable()->comment('order up to, base unit');
            $t->timestamps();
            $t->unique(['item_id', 'warehouse_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_levels');
        Schema::table('stock_document_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('lot_id');
            $t->dropColumn(['role', 'lot_no', 'production_date', 'expiry_date', 'input_quantity', 'cost_share', 'value']);
        });
        Schema::table('stock_documents', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reviewed_by');
            $t->dropColumn(['loss_treatment', 'reviewed_at']);
        });
        Schema::table('invoice_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('lot_id');
            $t->dropColumn(['lot_no', 'production_date', 'expiry_date']);
        });
        Schema::table('stock_moves', fn (Blueprint $t) => $t->dropConstrainedForeignId('lot_id'));
        Schema::dropIfExists('stock_lots');
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['track_lots', 'shelf_life_days', 'expiry_alert_days']));
    }
};
