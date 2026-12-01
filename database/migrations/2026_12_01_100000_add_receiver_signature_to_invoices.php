<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The customer's own signature, drawn on the shared invoice link (email / WhatsApp). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->string('receiver_signature_path')->nullable();
            $t->string('receiver_name')->nullable();
            $t->timestamp('receiver_signed_at')->nullable();
            $t->string('receiver_ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['receiver_signature_path', 'receiver_name', 'receiver_signed_at', 'receiver_ip']));
    }
};
