<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envio de documentos aos bancos com nota — suporte a:
 *  - rascunho persistente por processo (bank_send_drafts): a GC guarda a nota,
 *    bancos e documentos escolhidos e retoma depois;
 *  - agendamento (scheduled_bank_sends): o envio é feito automaticamente na
 *    data/hora escolhida por um comando agendado.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded: the dev server's DB already carries these tables from when
        // the branch was exercised there, without the matching migrations rows
        // — an unguarded create would (and did) bring the deploy down.
        if (!Schema::hasTable('bank_send_drafts')) {
            Schema::create('bank_send_drafts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->unique()->constrained('proposals')->cascadeOnDelete();
                $table->text('note')->nullable();
                $table->json('recipients')->nullable();   // [{bank_name, email}]
                $table->json('document_ids')->nullable(); // ids dos documentos selecionados
                $table->timestamp('scheduled_at')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('scheduled_bank_sends')) {
            return;
        }

        Schema::create('scheduled_bank_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained('proposals')->cascadeOnDelete();
            $table->text('note');
            $table->json('recipients');    // [{bank_name, email}]
            $table->json('document_ids');  // ids dos documentos a enviar
            $table->timestamp('scheduled_at');
            $table->string('status')->default('pending'); // pending | sent | failed | cancelled
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_bank_sends');
        Schema::dropIfExists('bank_send_drafts');
    }
};
