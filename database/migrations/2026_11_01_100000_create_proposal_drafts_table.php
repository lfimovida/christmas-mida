<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-324 — os rascunhos da emissão de propostas passam do localStorage do
 * browser para a conta do utilizador, para continuar noutro dispositivo
 * (decisão do André, 26/10: só o dono os vê, 30 dias, o CC volta a ser
 * carregado). `payload` é a sessão do assistente, cifrada (cast
 * `encrypted:array`): leva dados de clientes, incluindo respostas de saúde.
 * Nunca leva ficheiros nem caminhos de ficheiros (ProposalDraft::sanitize).
 *
 * O dev tem tabelas MyISAM: o cascadeOnDelete pode não fazer nada lá, por isso
 * o User::deleting apaga também os rascunhos à mão.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proposal_drafts')) {
            return;
        }

        Schema::create('proposal_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('business_sector_id')->nullable();
            // Só o tipo de proposta («Seguros - Vida Pleno»), nunca o cliente.
            $table->string('name', 120);
            $table->longText('payload');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_drafts');
    }
};
