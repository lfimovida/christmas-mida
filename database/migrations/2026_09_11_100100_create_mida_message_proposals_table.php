<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100199 — que mensagens da Mida leram ou escreveram um processo.
 *
 * A resposta da Mida repete o que a ferramenta devolveu (as notas do processo,
 * texto sobre o cliente), mas `mida_messages` só tem `conversation_id` e
 * `content`: a retirada de consentimento não tinha por onde as encontrar. O
 * MidaChatService regista aqui a ligação de cada turno que usou uma ferramenta
 * de processo, e o expurgo apaga o texto dessas mensagens.
 *
 * Sem chave estrangeira para `proposals`, como `bank_fines.proposal_id`: a
 * ligação serve o expurgo, não a integridade do processo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_message_proposals')) {
            Schema::create('mida_message_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('mida_message_id')->constrained('mida_messages')->cascadeOnDelete();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->unique(['mida_message_id', 'proposal_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_message_proposals');
    }
};
