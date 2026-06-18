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
            // Trainee designated as responsible for that day (set on the schedule detail).
            $table->foreignId('responsible_trainee_id')
                ->nullable()
                ->after('trainee_id')
                ->constrained('academy_trainees')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->dropForeign(['responsible_trainee_id']);
            $table->dropColumn('responsible_trainee_id');
        });
    }
};
