<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campanhas / anúncios pagos de um processo de imobiliário — LF-100243.
 *
 * **Registo manual, sem integração** (André, 06/09: «regista agora, integra
 * depois»). O que se guarda é exactamente o que o André listou: nome, canal,
 * investimento e datas. A publicação automática na Meta é cartão próprio.
 *
 * O que NÃO está aqui é tão importante como o que está: **não há coluna
 * `leads_recebidas`**. O XD mostra «Leads Recebidas 23» e a tentação era
 * guardar o número; um contador guardado fica desactualizado no instante
 * seguinte e passa a ser uma frase verdadeira sobre um estado que já não
 * existe. As leads ligam-se por `leads.real_estate_campaign_id` e contam-se.
 *
 * O **estado** (agendada / a decorrer / terminada) também não é coluna: sai das
 * datas, em RealEstateCampaign::status().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('real_estate_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_process_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('channel', 32);
            $table->decimal('investment', 10, 2)->nullable();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['real_estate_process_id', 'starts_at'], 're_campaigns_process_start_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_campaigns');
    }
};
