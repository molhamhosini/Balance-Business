<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Personal notes and reminders: each user writes notes with an optional due date; the app reminds them when due. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('body')->nullable();
            $t->string('category', 20)->default('general');
            $t->date('due_date')->nullable();
            $t->unsignedSmallInteger('remind_days_before')->default(0);
            $t->date('remind_on')->nullable()->comment('due_date - remind_days_before, or a snoozed date');
            $t->string('repeat', 12)->default('none')->comment('none|weekly|monthly|quarterly|yearly');
            $t->boolean('is_shared')->default(false)->comment('visible to every user of the company');
            $t->string('status', 10)->default('open')->comment('open|done');
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'user_id', 'status', 'remind_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notes');
    }
};
