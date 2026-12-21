<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Revision Ladder — spaced-repetition topics (repetitive-feature.md §6).
// One row per reviewable study topic (a CEH module, a lab, a chapter).
// Topics are captured from logged time blocks via the "Add to revision"
// button; there is no manual topic-creation form.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revision_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('deck', 120)->nullable()->index();
            $table->string('title', 255);
            // Encrypted cast (same as Goal.description) — study notes are
            // private user data.
            $table->text('description')->nullable();
            $table->foreignId('source_time_block_id')->nullable()
                ->constrained('time_blocks')->nullOnDelete();
            $table->json('ladder');
            $table->unsignedTinyInteger('step_index')->default(0);
            $table->unsignedTinyInteger('fuzzy_streak')->default(0);
            $table->date('next_due_date')->nullable();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->unsignedSmallInteger('overdue_days')->default(0);
            $table->enum('status', ['active', 'paused', 'graduated', 'needs_relearn'])->default('active');
            $table->date('paused_until')->nullable();
            $table->timestamp('graduated_at')->nullable();
            $table->timestamps();

            // The daily-queue query: user's queueable topics due on/before X.
            $table->index(['user_id', 'status', 'next_due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_topics');
    }
};