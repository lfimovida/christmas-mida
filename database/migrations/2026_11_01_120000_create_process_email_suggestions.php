<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100456 — emails perdidos: a triagem de um email da caixa que não casou
 * com nenhum processo (sem token no assunto, sem resposta a um email nosso)
 * guarda aqui o resultado, UMA linha por email, para não o voltar a mandar ao
 * modelo (custo) e para a dona confirmar ou rejeitar a sugestão.
 *
 * Só identificadores, números e códigos fixos: nunca o assunto, o remetente,
 * o prompt nem a resposta do modelo (o «porquê» é um código de uma lista
 * fechada, App\Models\ProcessEmailSuggestion::REASONS).
 *
 *  - status: none (não parece de um processo / sem candidatos), pending (há
 *    sugestão à espera da dona), confirmed (ela ligou o email ao processo),
 *    rejected (ela disse que não), failed (o modelo falhou; não se repete).
 *  - likelihood: a 1.ª fase (local, sem IA), 0–100.
 *  - confidence: a 2.ª fase (o modelo), 0–100; null sem chamada ao modelo.
 *  - prompt_tokens / completion_tokens: o consumo, para medir o custo.
 *
 * Retenção: segue o email (MailboxRetention apaga a linha com o índice) e a
 * retirada de consentimento do processo sugerido apaga a sugestão
 * (RgpdConsentWithdrawalService::purgeProcessEmails).
 *
 * Sem chaves estrangeiras (MyISAM em dev/prod).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('process_email_suggestions')) {
            return;
        }

        Schema::create('process_email_suggestions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('process_email_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('proposal_id')->nullable()->index();
            $table->string('status', 16);
            $table->string('source', 16)->nullable();
            $table->unsignedTinyInteger('likelihood')->default(0);
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('reason', 32)->nullable();
            $table->string('prompt_version', 40)->nullable();
            $table->string('model', 190)->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_email_suggestions');
    }
};
