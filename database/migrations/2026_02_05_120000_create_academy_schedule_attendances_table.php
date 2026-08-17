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
        if (! Schema::hasTable('academy_schedule_attendances')) {
            Schema::create('academy_schedule_attendances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('schedule_id')->constrained('academy_schedules')->onDelete('cascade');
                $table->foreignId('trainee_id')->constrained('academy_trainees')->onDelete('cascade');
                $table->enum('status', ['present', 'absent'])->default('present');
                $table->timestamps();

                $table->unique(['schedule_id', 'trainee_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_schedule_attendances');
    }
};
