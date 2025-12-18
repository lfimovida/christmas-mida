<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->enum('schedule_type', ['aula', 'other'])->default('other')->after('id');
            $table->foreignId('module_id')->nullable()->after('class_id')->constrained('academy_modules')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->dropColumn('schedule_type');
            $table->dropForeign(['module_id']);
            $table->dropColumn('module_id');
        });
    }
};
