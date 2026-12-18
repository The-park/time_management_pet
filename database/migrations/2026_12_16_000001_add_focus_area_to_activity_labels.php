<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_labels', function (Blueprint $table) {
            $table->string('focus_area', 20)->default('life')->after('category');
            $table->index(['user_id', 'focus_area'], 'activity_labels_user_focus_area_index');
        });
    }

    public function down(): void
    {
        Schema::table('activity_labels', function (Blueprint $table) {
            $table->dropIndex('activity_labels_user_focus_area_index');
            $table->dropColumn('focus_area');
        });
    }
};
