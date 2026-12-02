<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Internal chat: one room per company, and private conversations between two users. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $t) {
            $t->id();
            $t->string('type', 10)->comment('company, direct');
            $t->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete()->comment('company room');
            $t->foreignId('user_a_id')->nullable()->constrained('users')->cascadeOnDelete()->comment('direct: lower user id');
            $t->foreignId('user_b_id')->nullable()->constrained('users')->cascadeOnDelete()->comment('direct: higher user id');
            $t->timestamp('last_message_at')->nullable();
            $t->timestamps();
            $t->unique(['type', 'company_id', 'user_a_id', 'user_b_id'], 'chat_conv_unique');
        });
        Schema::create('chat_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->text('body')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->timestamps();
            $t->index(['conversation_id', 'id']);
        });
        Schema::create('chat_reads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('last_read_id')->default(0);
            $t->timestamps();
            $t->unique(['conversation_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_reads');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_conversations');
    }
};
