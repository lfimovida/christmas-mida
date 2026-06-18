<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additional trainers (formadores) assigned to a turma, beyond the main
     * `formador_id` on academy_classes. "All trainers" = formador_id ∪ pivot.
     */
    public function up(): void
    {
        // Guarded so a re-run after a previous (re-timestamped) deploy is a no-op.
        if (Schema::hasTable('academy_class_trainer')) {
            return;
        }

        Schema::create('academy_class_trainer', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('academy_classes')->cascadeOnDelete();
            $table->foreignId('trainer_id')->constrained('academy_trainers')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['class_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_class_trainer');
    }
};
