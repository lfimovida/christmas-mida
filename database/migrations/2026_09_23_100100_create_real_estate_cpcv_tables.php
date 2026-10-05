<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CPCV — LF-100244 (F5 do épico LF-1148), ecrã 54 do XD.
 *
 * Resposta da Margarida (09/09, Q6): **cada CPCV é diferente**. A Mida ajuda a
 * redigir, mas **as cláusulas são escritas pelo consultor**. Daí a forma desta
 * tabela: não há template, não há cláusulas semeadas, não há texto nosso com
 * peso jurídico. Há uma **lista ordenada de cláusulas** (`clauses`) que nasce
 * vazia e que alguém escreve.
 *
 * `source_snapshot` é a lição da F4: guarda o preço da proposta escolhida e o
 * preço pedido **no momento em que as cláusulas foram gravadas**. Se qualquer
 * um mudar, o ecrã compara e diz o que mudou, em vez de mostrar um rascunho
 * que descreve um preço que já não existe.
 *
 * `real_estate_cpcv_signature_requests` é o irmão do
 * `real_estate_listing_contract_requests`, e pela mesmíssima razão: o
 * documento assinado pode chegar **de fora** (link público), e o que chega de
 * fora entra como RECEBIDO. Só a validação do consultor escreve o
 * `signed_document_id` do CPCV.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('real_estate_cpcvs')) {
            Schema::create('real_estate_cpcvs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('real_estate_process_id')->unique();
                // A proposta sobre a qual este CPCV é redigido (a escolhida).
                $table->unsignedBigInteger('real_estate_offer_id')->nullable();

                // [{title, body}, …] — escritas pelo consultor. Nunca semeadas.
                $table->json('clauses')->nullable();
                $table->timestamp('clauses_updated_at')->nullable();
                $table->unsignedBigInteger('clauses_updated_by')->nullable();

                // O que era verdade quando as cláusulas foram gravadas.
                $table->json('source_snapshot')->nullable();

                $table->unsignedBigInteger('signed_document_id')->nullable();
                $table->timestamp('signed_registered_at')->nullable();
                $table->unsignedBigInteger('signed_registered_by')->nullable();

                $table->timestamps();
            });
        }

        if (! Schema::hasTable('real_estate_cpcv_signature_requests')) {
            Schema::create('real_estate_cpcv_signature_requests', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('real_estate_process_id');
                $table->unsignedBigInteger('real_estate_cpcv_id')->nullable();
                $table->unsignedBigInteger('consultant_id')->nullable();

                // A quem foi pedido: pode ser o proprietário ou o comprador, e
                // o nome/email ficam aqui porque o destinatário deste pedido
                // não é necessariamente o proprietário do processo.
                $table->string('recipient_name')->nullable();
                $table->string('recipient_email')->nullable();

                $table->string('token', 64)->unique();
                $table->timestamp('sent_at')->nullable();

                $table->unsignedBigInteger('document_id')->nullable();
                $table->timestamp('uploaded_at')->nullable();
                $table->string('uploaded_ip', 45)->nullable();
                $table->string('uploaded_user_agent', 255)->nullable();

                $table->timestamp('validated_at')->nullable();
                $table->unsignedBigInteger('validated_by')->nullable();
                $table->timestamp('superseded_at')->nullable();

                $table->timestamps();

                $table->index('real_estate_process_id', 'recsr_process_idx');
                $table->index(['real_estate_process_id', 'superseded_at'], 'recsr_process_superseded_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_cpcv_signature_requests');
        Schema::dropIfExists('real_estate_cpcvs');
    }
};
