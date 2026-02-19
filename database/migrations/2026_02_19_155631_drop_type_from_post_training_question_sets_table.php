<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_training_question_sets', function (Blueprint $table) {
            $table->dropIndex(['type', 'is_active']);
            $table->dropColumn('type');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('post_training_question_sets', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->enum('type', ['academy', 'marketing'])->default('academy')->after('id');
            $table->index(['type', 'is_active']);
        });
    }
};
