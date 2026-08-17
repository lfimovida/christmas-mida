<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dados do Gestor Responsável de cada banco, POR PROCESSO. Ao contrário de
 * bank_contacts (cadastro-mestre global do banco, gerido na página "Gestão dos
 * Bancos Mutuantes"), estes dados são preenchidos à mão em cada processo, na
 * secção por baixo do mapa de simulações, e não afetam o banco global nem os
 * outros processos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_bank_managers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proposal_id');
            $table->string('bank_name');
            $table->string('gestor_nome')->nullable();
            $table->string('email')->nullable();
            $table->string('gestor_contacto')->nullable();
            $table->timestamps();

            $table->unique(['proposal_id', 'bank_name']);
            $table->index('proposal_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_bank_managers');
    }
};
