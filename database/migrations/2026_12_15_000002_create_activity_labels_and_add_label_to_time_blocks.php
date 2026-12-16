<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('category', 32);
            $table->string('color', 7)->default('#0f766e');
            $table->boolean('is_archived')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'name'], 'activity_labels_user_name_unique');
        });

        Schema::table('time_blocks', function (Blueprint $table) {
            $table->unsignedBigInteger('custom_label_id')->nullable()->after('category');
            $table->string('custom_label_name', 80)->nullable()->after('custom_label_id');
            $table->foreign('custom_label_id', 'time_blocks_custom_label_foreign')
                ->references('id')->on('activity_labels')->nullOnDelete();
            $table->index(['user_id', 'custom_label_id', 'start_time'], 'time_blocks_label_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('time_blocks', function (Blueprint $table) {
            $table->dropForeign('time_blocks_custom_label_foreign');
            $table->dropIndex('time_blocks_label_date_index');
            $table->dropColumn(['custom_label_id', 'custom_label_name']);
        });
        Schema::dropIfExists('activity_labels');
    }
};
