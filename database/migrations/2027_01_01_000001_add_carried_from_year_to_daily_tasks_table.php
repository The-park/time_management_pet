<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Yearly carry-over fix (2027-01-01): a pending yearly task must roll into
// the new calendar year instead of silently disappearing from /tasks when
// the year changes (the "added in 2026, invisible in 2027" bug).
//
// `carried_from_year` keeps the FIRST year the task was carried from — the
// same "original story" rule the daily `rolled_from` trail follows — and is
// nullable so every existing row and every daily task stays untouched.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('carried_from_year')->nullable()->after('year');
        });
    }

    public function down(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table) {
            $table->dropColumn('carried_from_year');
        });
    }
};