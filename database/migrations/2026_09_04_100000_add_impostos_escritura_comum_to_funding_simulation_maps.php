<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1150 — os impostos da escritura (IMT + Imposto do Selo) passam a ser um
 * valor DO CENÁRIO e não de uma coluna de banco.
 *
 * O código já assumia que não dependem do banco (é por isso que têm linha
 * própria — ver o comentário em FineFieldMapper::SCENARIO_MAP_COLUMNS), mas o
 * valor continuava a ser gravado por linha e só era preenchido a partir da FINE
 * do banco analisado: analisar a FINE do BPI enchia a célula do BPI e deixava a
 * CGD, o Santander, etc. em branco.
 *
 * Modelo:
 *  - `impostos_escritura_comum` — o valor COMUM do cenário. Como o mapa não tem
 *    tabela de cenários (um cenário são as N linhas com o mesmo
 *    `scenario_index`), grava-se igual em todas as linhas do cenário, tal como
 *    já acontece com `scenario_name` / `scenario_type`.
 *  - `impostos_escritura_proprio` — esta coluna DIVERGE: não segue o valor
 *    comum e mantém o seu (`impostos_escritura`).
 *  - `impostos_escritura` — continua a ser o valor EFETIVO da coluna (o comum,
 *    ou o próprio quando diverge). Fica materializado por linha de propósito:
 *    o PDF, a página pública de escolha de banco e o FineReportWriter leem-no
 *    tal como liam, e um mapa gravado antes desta alteração continua a ler-se
 *    exatamente como está (nenhuma reescrita de dados).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_simulation_maps', 'impostos_escritura_comum')) {
                $table->string('impostos_escritura_comum')->nullable()->after('impostos_escritura');
            }
            if (! Schema::hasColumn('funding_simulation_maps', 'impostos_escritura_proprio')) {
                $table->boolean('impostos_escritura_proprio')->default(false)->after('impostos_escritura_comum');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            foreach (['impostos_escritura_comum', 'impostos_escritura_proprio'] as $column) {
                if (Schema::hasColumn('funding_simulation_maps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
