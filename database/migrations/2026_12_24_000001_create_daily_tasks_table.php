<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Daily & Yearly to-do tasks (TASKS_FEATURE_TRACKER.md §2).
// One table serves both kinds: 'daily' tasks carry a due_date and roll
// forward when missed ("rolled over from <date>"); 'yearly' tasks are the
// user's list of necessary things to accomplish within a calendar year
// (hard-capped at DailyTask::YEARLY_LIMIT per year).
//
// title/description use the model's `encrypted` cast — same protection as
// TimeBlock.reason / Goal.description (tracker point T7).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['daily', 'yearly'])->default('daily');
            // Encrypted at rest (text column — ciphertext is longer than
            // the plaintext it replaces, same as the other encrypted casts).
            $table->text('title');
            $table->text('description')->nullable();
            // Daily: the day the task should be done (defaults to today).
            // Yearly: optional target date inside the task's year.
            $table->date('due_date')->nullable();
            $table->enum('status', ['pending', 'completed'])->default('pending');
            $table->timestamp('completed_at')->nullable();
            // Rollover trail: the FIRST day the task was missed (kept across
            // repeated rollovers so the badge always shows the original
            // date) plus how many times it has rolled.
            $table->date('rolled_from')->nullable();
            $table->unsignedSmallInteger('rollover_count')->default(0);
            // Yearly tasks belong to a calendar-year list (e.g. 2026).
            $table->unsignedSmallInteger('year')->nullable();
            $table->timestamps();

            // Pending daily queue: user's tasks due on/before X.
            $table->index(['user_id', 'kind', 'status', 'due_date']);
            // Yearly list lookup + cap check.
            $table->index(['user_id', 'kind', 'year']);
            // "Tasks completed on <date>" (history day page, tracker T4).
            $table->index(['user_id', 'status', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_tasks');
    }
};