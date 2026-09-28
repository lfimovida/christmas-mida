<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O contrato de angariação passa a poder ser pedido por link ao proprietário,
 * como o RGPD (decisão do Ricardo, 22/09/2026, uniformizando as duas vias que
 * o proprietário vê). O upload pelo consultor continua a existir para o papel.
 *
 * Tabela própria e não colunas no processo, pelas mesmas razões que a do RGPD:
 * um contrato pode ser pedido mais do que uma vez (o primeiro PDF vem errado,
 * as condições mudam), e o que se quer guardar é a série de pedidos, com a
 * prova de cada um — quem pediu, quando, de que endereço veio o ficheiro.
 * Uma coluna por processo guardaria só o último e perderia o rasto.
 *
 * `validated_at` é o que distingue esta via da outra: o ficheiro que chega pelo
 * link entra como RECEBIDO, não como registado. Só quando o consultor o valida
 * é que o `listing_contract_document_id` do processo passa a apontar para ele —
 * e é esse campo, e só esse, que abre o portão da etapa. Assim um PDF errado
 * enviado pelo proprietário não empurra o processo para a frente sozinho.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('real_estate_listing_contract_requests')) {
            return;
        }

        // Os índices levam nome explícito e curto. O nome que o Laravel gera
        // sozinho para esta tabela — `real_estate_listing_contract_requests_
        // real_estate_process_id_index` — tem 66 caracteres e o MySQL corta aos
        // 64: a migração rebentava a meio, deixando a tabela criada e sem
        // índices, e a guarda `hasTable` acima fazia a execução seguinte
        // devolver «DONE» sobre esse estado partido.
        Schema::create('real_estate_listing_contract_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('real_estate_process_id');
            $table->unsignedBigInteger('consultant_id')->nullable();

            $table->string('token', 64)->unique();
            $table->timestamp('sent_at')->nullable();

            // O ficheiro que o proprietário enviou, enquanto ainda não é o
            // contrato do processo. Nullable: o pedido existe desde que sai.
            $table->unsignedBigInteger('document_id')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->string('uploaded_ip', 45)->nullable();
            $table->string('uploaded_user_agent', 255)->nullable();

            $table->timestamp('validated_at')->nullable();
            $table->unsignedBigInteger('validated_by')->nullable();

            // Um pedido novo substitui o anterior: o link antigo deixa de abrir.
            $table->timestamp('superseded_at')->nullable();

            $table->timestamps();

            $table->index('real_estate_process_id', 'relcr_process_idx');
            $table->index(['real_estate_process_id', 'superseded_at'], 'relcr_process_superseded_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_listing_contract_requests');
    }
};
