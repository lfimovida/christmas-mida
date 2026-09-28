<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga uma lead do Centro de Leads à campanha que a trouxe — LF-100243.
 *
 * O cartão é explícito: as leads que chegam pelas campanhas «ligam ao que já
 * existe no Centro de Leads ([[LF-311]]) em vez de criar um segundo sítio para
 * as leads viverem». Por isso a lead continua a ser uma `leads` como todas as
 * outras — com o mesmo funil, a mesma visibilidade, o mesmo histórico — e só
 * ganha a origem.
 *
 * `nullOnDelete`: apagar uma campanha nunca apaga leads. A lead fica, perde a
 * atribuição de origem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('real_estate_campaign_id')
                ->nullable()
                ->after('real_estate_lead_id')
                ->constrained('real_estate_campaigns')
                ->nullOnDelete();

            $table->index('real_estate_campaign_id', 'leads_re_campaign_idx');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign(['real_estate_campaign_id']);
            $table->dropIndex('leads_re_campaign_idx');
            $table->dropColumn('real_estate_campaign_id');
        });
    }
};
