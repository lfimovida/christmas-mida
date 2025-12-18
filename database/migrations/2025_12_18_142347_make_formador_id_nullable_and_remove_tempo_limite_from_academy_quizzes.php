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
        Schema::table('academy_quizzes', function (Blueprint $table) {
            // Make formador_id nullable
            $table->foreignId('formador_id')->nullable()->change();
            
            // Remove tempo_limite column
            $table->dropColumn('tempo_limite');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_quizzes', function (Blueprint $table) {
            // Re-add tempo_limite column
            $table->integer('tempo_limite')->nullable()->after('descricao');
            
            // Make formador_id not nullable again (this might fail if there are null values)
            $table->foreignId('formador_id')->nullable(false)->change();
        });
    }
};
