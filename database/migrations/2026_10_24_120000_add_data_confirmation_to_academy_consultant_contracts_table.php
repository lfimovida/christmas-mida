<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1509 (parte 2) — os dados da minuta confirmados pelo formando.
 *
 *  - cc_read_at: quando a cópia do Cartão de Cidadão já carregada na
 *    candidatura foi lida para preencher o que faltava. Marca-se ANTES da
 *    leitura: cada contrato lê o CC no máximo uma vez, mesmo que falhe.
 *  - contract_data_sources: de onde veio cada campo preenchido pela plataforma
 *    ({"numero_cc": "cc", "morada": "formando"}). Só nomes de campos e a
 *    origem, nunca os valores. Sai com a cópia do BI/CC e com o contrato
 *    (LF-100185 / LF-1159).
 *  - data_confirmed_at: quando o formando confirmou os dados; a minuta só se
 *    descarrega depois disso, se havia campos em falta ou lidos do CC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_consultant_contracts', 'cc_read_at')) {
                $table->timestamp('cc_read_at')->nullable()->after('generated_at');
            }
            if (! Schema::hasColumn('academy_consultant_contracts', 'contract_data_sources')) {
                $table->json('contract_data_sources')->nullable()->after('cc_read_at');
            }
            if (! Schema::hasColumn('academy_consultant_contracts', 'data_confirmed_at')) {
                $table->timestamp('data_confirmed_at')->nullable()->after('contract_data_sources');
            }
        });
    }

    public function down(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            foreach (['cc_read_at', 'contract_data_sources', 'data_confirmed_at'] as $column) {
                if (Schema::hasColumn('academy_consultant_contracts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
