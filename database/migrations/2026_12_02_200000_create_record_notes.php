<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notes / conversation on a document (invoice, voucher, entry…) with @mentions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->morphs('notable');
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->text('body')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->string('url', 500)->nullable()->comment('page of the document, for mention links');
            $t->timestamps();
        });
        Schema::create('record_note_mentions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('record_note_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->unique(['record_note_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_note_mentions');
        Schema::dropIfExists('record_notes');
    }
};
