<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Immutable audit log for Revision Ladder reviews (repetitive-feature.md §6).
// Every rating — including system-generated 'system_downgrade' and user-
// triggered 'relearn' entries — lands here so history is never rewritten.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revision_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('revision_topic_id')->constrained()->cascadeOnDelete();
            // Denormalized for tenant-scoped queries without joining topics.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('reviewed_at');
            $table->enum('rating', ['got_it', 'fuzzy', 'forgot', 'system_downgrade', 'relearn']);
            $table->unsignedTinyInteger('from_step');
            $table->unsignedTinyInteger('to_step');
            // Snapshot of the schedule decision; null when the topic graduated.
            $table->date('next_due')->nullable();
            // Optional per-review reflection (encrypted cast on the model).
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'reviewed_at']);
            $table->index('revision_topic_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_reviews');
    }
};