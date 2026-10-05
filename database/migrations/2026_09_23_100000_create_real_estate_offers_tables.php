<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propostas de compra — LF-100244 (F5 do épico LF-1148), ecrã 53 do XD.
 *
 * A Margarida (09/09) deu **duas vias** e disse qual é a principal: o consultor
 * regista uma proposta à mão, e o **comprador submete pelo link público**. E
 * uma terceira página, que ela própria disse estar «por desenhar»: o
 * **proprietário escolhe** entre as propostas e descarrega o registo.
 *
 * Três tabelas, e a razão de serem três:
 *
 * 1. `real_estate_offer_links` — o link que o consultor publica para os
 *    compradores. Um token por processo, revogável: um anúncio corre o mundo e
 *    o consultor tem de poder fechar a porta sem apagar o que já entrou. As
 *    propostas ficam presas ao link por onde entraram.
 *
 * 2. `real_estate_offers` — a proposta em si. A coluna que manda é
 *    **`registered_at`**: uma proposta que chega pelo link entra com ela a
 *    NULL — está *recebida*, não *registada*. Só o consultor, autenticado, a
 *    regista, e só uma proposta registada conta para alguma coisa (vai ao
 *    proprietário, pode ser aceite, pode dar origem ao CPCV). É a mesma
 *    disciplina do contrato de angariação (`validated_at`), pela mesma razão:
 *    **nada que venha de fora move o processo sozinho**.
 *
 * 3. `real_estate_offer_choice_requests` — o pedido de escolha ao
 *    proprietário, decalcado do `real_estate_listing_contract_requests`: token
 *    de 64 caracteres, prova com data, hora e endereço, e um pedido novo
 *    substitui o anterior. Leva um **snapshot** das propostas enviadas, porque
 *    o proprietário tem de escolher entre aquilo que lhe foi mostrado — e se
 *    a lista mudou entretanto, a página di-lo em vez de fingir que não mudou.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('real_estate_offer_links')) {
            Schema::create('real_estate_offer_links', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('real_estate_process_id');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('token', 64)->unique();
                $table->timestamp('revoked_at')->nullable();
                $table->unsignedBigInteger('revoked_by')->nullable();
                $table->timestamps();

                // Nomes explícitos e curtos: o nome automático desta tabela
                // passaria dos 64 caracteres do MySQL e a migração rebentava a
                // meio (a mesma armadilha da LF-1166).
                $table->index('real_estate_process_id', 'reol_process_idx');
                $table->index(['real_estate_process_id', 'revoked_at'], 'reol_process_revoked_idx');
            });
        }

        if (! Schema::hasTable('real_estate_offers')) {
            Schema::create('real_estate_offers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('real_estate_process_id');
                // Null = entrada manual pelo consultor.
                $table->unsignedBigInteger('real_estate_offer_link_id')->nullable();
                $table->string('source', 20)->default('consultor'); // consultor | link_publico

                $table->string('buyer_name');
                $table->string('buyer_email')->nullable();
                $table->string('buyer_phone', 40)->nullable();
                $table->string('buyer_nif', 20)->nullable();

                $table->decimal('amount', 12, 2);
                // O preço pedido NO MOMENTO em que a proposta entrou. A
                // diferença que o ecrã mostra é calculada ao vivo contra o
                // preço ATUAL; este snapshot existe para se poder dizer «o
                // preço mudou desde que esta proposta chegou» em vez de
                // afirmar uma diferença sobre um preço que já não é o mesmo.
                $table->decimal('asking_price_snapshot', 12, 2)->nullable();
                // «Se quer crédito connosco ou não» (XD 53). Null = não disse.
                $table->boolean('wants_our_credit')->nullable();
                $table->text('message')->nullable();
                $table->text('consultant_notes')->nullable();

                $table->timestamp('received_at')->nullable();
                $table->string('received_ip', 45)->nullable();
                $table->string('received_user_agent', 255)->nullable();

                // RECEBIDA vs REGISTADA. Esta coluna é o portão.
                $table->timestamp('registered_at')->nullable();
                $table->unsignedBigInteger('registered_by')->nullable();

                $table->timestamp('rejected_at')->nullable();
                $table->unsignedBigInteger('rejected_by')->nullable();
                $table->string('rejection_reason', 500)->nullable();

                $table->timestamp('withdrawn_at')->nullable();
                $table->unsignedBigInteger('withdrawn_by')->nullable();
                $table->string('withdrawal_reason', 500)->nullable();

                // A aceitação é do consultor, DEPOIS de o proprietário
                // escolher: a escolha do proprietário regista-se no pedido, a
                // aceitação regista-se aqui.
                $table->timestamp('accepted_at')->nullable();
                $table->unsignedBigInteger('accepted_by')->nullable();

                $table->timestamps();

                $table->index('real_estate_process_id', 'reo_process_idx');
                $table->index(['real_estate_process_id', 'registered_at'], 'reo_process_registered_idx');
                $table->index('real_estate_offer_link_id', 'reo_link_idx');
            });
        }

        if (! Schema::hasTable('real_estate_offer_choice_requests')) {
            Schema::create('real_estate_offer_choice_requests', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('real_estate_process_id');
                $table->unsignedBigInteger('consultant_id')->nullable();
                $table->string('token', 64)->unique();
                $table->timestamp('sent_at')->nullable();

                // As propostas TAL COMO FORAM ENVIADAS. O proprietário escolhe
                // entre isto; a página compara com o estado de agora.
                $table->json('offers_snapshot')->nullable();
                $table->decimal('asking_price_snapshot', 12, 2)->nullable();

                $table->unsignedBigInteger('chosen_offer_id')->nullable();
                $table->timestamp('chosen_at')->nullable();
                $table->string('chosen_ip', 45)->nullable();
                $table->string('chosen_user_agent', 255)->nullable();

                // O consultor viu a escolha e registou-a (é isso que marca a
                // proposta como aceite). Sem isto, a escolha do proprietário
                // ficava a mover o processo sozinha.
                $table->timestamp('acknowledged_at')->nullable();
                $table->unsignedBigInteger('acknowledged_by')->nullable();

                $table->timestamp('superseded_at')->nullable();
                $table->timestamps();

                $table->index('real_estate_process_id', 'reocr_process_idx');
                $table->index(['real_estate_process_id', 'superseded_at'], 'reocr_process_superseded_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_offer_choice_requests');
        Schema::dropIfExists('real_estate_offers');
        Schema::dropIfExists('real_estate_offer_links');
    }
};
