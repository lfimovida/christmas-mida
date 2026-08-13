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
        if (! Schema::hasTable('academy_class_enrollments')) {
            Schema::create('academy_class_enrollments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('class_id')->constrained('academy_classes')->onDelete('cascade');
                $table->foreignId('trainee_id')->constrained('academy_trainees')->onDelete('cascade');
                $table->date('enrollment_date');
                $table->integer('attendance_count')->default(0);
                $table->integer('absences_count')->default(0);
                $table->enum('status', ['enrolled', 'completed', 'dropped'])->default('enrolled');
                $table->timestamps();
            
                $table->unique(['class_id', 'trainee_id']);
                $table->index('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_class_enrollments');
    }
};
