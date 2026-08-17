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
        if (! Schema::hasTable('academy_candidates')) {
            Schema::create('academy_candidates', function (Blueprint $table) {
                $table->id();
                $table->string('nome_completo');
                $table->string('email');
                $table->string('contacto');
                // Additional fields collected by formadora
                $table->date('data_nascimento')->nullable();
                $table->string('morada')->nullable();
                $table->string('codigo_postal')->nullable();
                $table->string('nif')->nullable();
                $table->string('numero_cc')->nullable(); // Cartão de Cidadão completo
                $table->date('validade_cc')->nullable();
                $table->string('telemovel')->nullable();
                $table->enum('cargo_pretendido', ['Consultor', 'Diretor de Equipa', 'Diretor Distrito Júnior'])->nullable();
                $table->string('nome_de')->nullable(); // Can be "SEM DE"
                $table->string('nome_ddj')->nullable();
                $table->string('nome_coordenador')->nullable();
                $table->string('localidade')->nullable();
                $table->enum('status', ['pending', 'registered', 'rejected', 'in_training', 'completed'])->default('pending');
                $table->timestamps();
            
                $table->index('email');
                $table->index('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_candidates');
    }
};
