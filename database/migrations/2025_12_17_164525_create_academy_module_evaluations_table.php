<?php

use App\Models\User;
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
        if (! Schema::hasTable('academy_module_evaluations')) {
            Schema::create('academy_module_evaluations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enrollment_id')->constrained('academy_class_enrollments')->onDelete('cascade');
                $table->foreignId('module_id')->constrained('academy_modules')->onDelete('cascade');
                $table->enum('evaluation_type', ['quiz', 'direct_grade'])->default('direct_grade');
                $table->foreignId('quiz_attempt_id')->nullable()->constrained('academy_quiz_attempts')->onDelete('set null');
                $table->decimal('grade', 5, 2)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('evaluated_by')->constrained('users')->onDelete('cascade');
                $table->date('evaluation_date');
                $table->timestamps();
            
                $table->unique(['enrollment_id', 'module_id']);
                $table->index('module_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_module_evaluations');
    }
};
