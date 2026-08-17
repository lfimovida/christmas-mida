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
        if (! Schema::hasTable('academy_classes')) {
            Schema::create('academy_classes', function (Blueprint $table) {
                $table->id();
                $table->string('nome');
                $table->foreignId('module_id')->constrained('academy_modules')->onDelete('cascade');
                $table->enum('tipo', ['consultor', 'diretor_equipa', 'diretor_distrito'])->default('consultor');
                $table->foreignId('formador_id')->nullable()->constrained('academy_trainers')->onDelete('set null');
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->enum('status', ['scheduled', 'in_progress', 'completed', 'cancelled'])->default('scheduled');
                $table->timestamps();
            
                $table->index('module_id');
                $table->index('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_classes');
    }
};
