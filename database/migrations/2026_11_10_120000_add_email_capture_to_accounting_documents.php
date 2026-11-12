<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1657 — documentos do pacote que vieram das caixas de email ligadas por
 * quem tem a «Contabilidade» (source = `email`).
 *
 *  - email_status: `classifying` (guardado, à espera da leitura da IA, que
 *    decide se é fatura/recibo/despesa — ainda invisível no pacote), `pending`
 *    («por confirmar»: a IA disse que é; ela confirma ou rejeita), `confirmed`,
 *    `rejected` (rejeitado por ela) ou `discarded` (a IA disse que não é). Nos
 *    dois últimos o ficheiro sai do disco e a linha fica só como marca (sem
 *    nome, remetente, assunto nem campos lidos), para uma releitura da caixa
 *    não o voltar a captar;
 *  - email_capture_key: sha1(dona da caixa | Message-ID | sha256 do anexo),
 *    única — a mesma mensagem lida duas vezes nunca dá dois documentos;
 *  - de onde veio: dona da caixa, remetente, assunto, Message-ID, data.
 *
 * Retenção: a do pacote (10 anos, AccountingDocument::RETENTION_YEARS).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_documents') || Schema::hasColumn('accounting_documents', 'email_status')) {
            return;
        }

        Schema::table('accounting_documents', function (Blueprint $table) {
            $table->string('email_status', 16)->nullable()->after('source');
            $table->char('email_capture_key', 40)->nullable()->unique('accounting_docs_email_key_unique');
            $table->unsignedBigInteger('email_owner_id')->nullable();
            $table->string('email_from', 255)->nullable();
            $table->string('email_subject', 255)->nullable();
            $table->string('email_message_id', 255)->nullable();
            $table->timestamp('email_received_at')->nullable();
            $table->timestamp('email_decided_at')->nullable();
            $table->unsignedBigInteger('email_decided_by')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_documents', 'email_status')) {
            return;
        }

        Schema::table('accounting_documents', function (Blueprint $table) {
            $table->dropUnique('accounting_docs_email_key_unique');
            $table->dropColumn([
                'email_status', 'email_capture_key', 'email_owner_id', 'email_from', 'email_subject',
                'email_message_id', 'email_received_at', 'email_decided_at', 'email_decided_by',
            ]);
        });
    }
};
