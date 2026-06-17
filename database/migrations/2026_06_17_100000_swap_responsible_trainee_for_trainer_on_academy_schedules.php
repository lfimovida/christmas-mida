<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The responsible person for a day is a trainer (formador), not a trainee.
     * Swap the column accordingly.
     */
    public function up(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            if (Schema::hasColumn('academy_schedules', 'responsible_trainee_id')) {
                $table->dropForeign(['responsible_trainee_id']);
                $table->dropColumn('responsible_trainee_id');
            }

            // Trainer (formador) designated as responsible for that day.
            // Guarded so the migration can be safely re-run when the column was
            // already added by a previous (re-timestamped) deploy.
            if (!Schema::hasColumn('academy_schedules', 'responsible_trainer_id')) {
                $table->foreignId('responsible_trainer_id')
                    ->nullable()
                    ->after('formador_id')
                    ->constrained('academy_trainers')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->dropForeign(['responsible_trainer_id']);
            $table->dropColumn('responsible_trainer_id');

            $table->foreignId('responsible_trainee_id')
                ->nullable()
                ->after('trainee_id')
                ->constrained('academy_trainees')
                ->nullOnDelete();
        });
    }
};
