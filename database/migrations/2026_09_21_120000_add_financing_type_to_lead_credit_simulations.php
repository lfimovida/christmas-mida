<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100235 (F4 da revisão do #348) — o TIPO DE FINANCIAMENTO que o cliente
 * escolheu no simulador público passa a ficar gravado com a simulação.
 *
 * O seletor existe desde a LF-14 e muda os números que o cliente vê: numa
 * transferência (mudança de banco) ou na medida 100% não há compra a tributar,
 * logo não há IMT nem Selo da aquisição. Só que a escolha morria no pedido — a
 * lead guardava montante, valor de aquisição, prazo e datas, e mais nada. O
 * cliente escolhia «Medida 100%», via impostos de escritura mais baixos, pedia
 * para ser contactado, e a Gestora que refazia a simulação a partir do cartão
 * da lead obtinha os números de «Aquisição»: dois conjuntos de valores para o
 * mesmo cliente, sem nada no ecrã a explicar a diferença.
 *
 * Nullable e sem default na base de dados: as linhas ANTERIORES a esta migração
 * não sabem o que foi escolhido, e escrever «aquisicao» nelas seria inventar um
 * dado. O leitor trata `null` como aquisição (era o único comportamento
 * possível antes da LF-14) mas a coluna guarda a diferença entre «foi aquisição»
 * e «não se sabe».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lead_credit_simulations')) {
            return;
        }
        if (Schema::hasColumn('lead_credit_simulations', 'financing_type')) {
            return;
        }

        Schema::table('lead_credit_simulations', function (Blueprint $table) {
            $table->string('financing_type', 32)->nullable()->after('term_years');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('lead_credit_simulations')) {
            return;
        }
        if (! Schema::hasColumn('lead_credit_simulations', 'financing_type')) {
            return;
        }

        Schema::table('lead_credit_simulations', function (Blueprint $table) {
            $table->dropColumn('financing_type');
        });
    }
};
