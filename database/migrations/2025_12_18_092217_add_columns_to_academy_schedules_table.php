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
            $table->foreignId('class_id')->nullable()->after('id')->constrained('academy_classes')->onDelete('cascade');
            $table->foreignId('formador_id')->nullable()->after('class_id')->constrained('academy_trainers')->onDelete('cascade');
            $table->foreignId('trainee_id')->nullable()->after('formador_id')->constrained('academy_trainees')->onDelete('cascade');
            $table->string('title')->after('trainee_id');
            $table->text('description')->nullable()->after('title');
            $table->dateTime('start_time')->after('description');
            $table->dateTime('end_time')->nullable()->after('start_time');
            $table->string('location')->nullable()->after('end_time');
            
            $table->index(['class_id', 'start_time']);
            $table->index(['trainee_id', 'start_time']);
            $table->index(['formador_id', 'start_time']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->dropForeign(['class_id']);
            $table->dropForeign(['formador_id']);
            $table->dropForeign(['trainee_id']);
            $table->dropColumn(['class_id', 'formador_id', 'trainee_id', 'title', 'description', 'start_time', 'end_time', 'location']);
        });
    }
};
