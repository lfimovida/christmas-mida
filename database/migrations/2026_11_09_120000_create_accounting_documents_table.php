<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1656 — os documentos do pacote mensal para a contabilidade.
 *
 * Uma linha por documento de um mês (period_year/period_month = o «mês» da
 * Diretora Financeira, que não é o civil: a folha de setembro foi até 19/10).
 * Duas origens:
 *
 *  - `upload` — ficheiro que ela carregou: cifrado (Crypt, APP_KEY) no disco
 *    privado, em `path`, com sha256 e tamanho dos bytes originais;
 *  - `commission_receipt` — recibo de comissão que um agente já carregou na
 *    plataforma: só a REFERÊNCIA (commission_receipt_id + document_id), nunca
 *    uma cópia. Pode ser excluído do pacote (`excluded_at`).
 *
 * Os campos lidos pela IA (doc_type … confidence) podem ser corrigidos por ela;
 * os corrigidos ficam em `reviewed_fields` e nenhuma releitura os volta a
 * escrever.
 *
 * Retenção: documentos de contabilidade guardam-se 10 anos (art. 123.º do
 * CIRC, art. 52.º do CIVA). Nada é apagado automaticamente.
 *
 * Sem chaves estrangeiras (MyISAM em dev/prod): um recibo que deixou de existir
 * deixa um id que já não resolve, e o ecrã diz que o ficheiro não está lá.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accounting_documents')) {
            return;
        }

        Schema::create('accounting_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            // true = o mês segue a data do documento (lida ou corrigida); false
            // = o mês foi escolhido por ela (carregado na página do mês, movido)
            // ou é o do carregamento do recibo do agente.
            $table->boolean('period_follows_date')->default(false);
            $table->string('source', 24);
            $table->unsignedBigInteger('commission_receipt_id')->nullable()->unique('accounting_docs_receipt_unique');
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('original_name', 200)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('mime', 64)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->char('sha256', 64)->nullable()->index('accounting_docs_sha_idx');
            $table->unsignedSmallInteger('pages')->nullable();

            $table->string('read_status', 16)->default('pending');
            $table->string('read_error', 32)->nullable();
            $table->string('text_source', 8)->nullable();
            $table->timestamp('read_at')->nullable();
            // Fila com ritmo (accounting:dispatch-reads): quando foi posto na
            // fila, não antes de quando volta a ser lido (pausa da IA) e
            // quantas tentativas automáticas já gastou.
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('read_not_before')->nullable();
            $table->unsignedTinyInteger('read_attempts')->default(0);

            $table->string('doc_type', 24)->nullable();
            $table->string('direction', 8)->nullable();
            $table->string('entity_name', 160)->nullable();
            $table->string('entity_nif', 16)->nullable();
            $table->string('doc_number', 64)->nullable();
            $table->date('doc_date')->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->decimal('vat', 12, 2)->nullable();
            $table->decimal('confidence', 3, 2)->nullable();
            $table->json('reviewed_fields')->nullable();

            $table->timestamp('excluded_at')->nullable();
            $table->unsignedBigInteger('excluded_by')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();

            $table->index(['period_year', 'period_month'], 'accounting_docs_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_documents');
    }
};
