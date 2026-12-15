<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('time_blocks_revision')->default(0);
        });

        Schema::table('time_blocks', function (Blueprint $table) {
            $table->string('source', 32)->nullable()->after('reason');
            $table->boolean('split_migrated')->default(false)->after('category_manual');
            $table->boolean('ambiguity_pending')->default(false)->after('split_migrated');
        });

        Schema::create('time_block_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->timestamps();
            $table->unique(['user_id', 'external_id'], 'time_block_deletions_user_external_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('time_block_deletions');
        Schema::table('time_blocks', function (Blueprint $table) {
            $table->dropColumn(['source', 'split_migrated', 'ambiguity_pending']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('time_blocks_revision');
        });
    }
};
