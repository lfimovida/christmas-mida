<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100650 — quem desligou a casa (tirou-a do site público).
     *
     *  - deactivated_by: 'process' (o «Suspender anúncio» de um processo),
     *    'management' (o interruptor da Gestão de Imóveis, ou uma desativação
     *    aprovada lá) ou 'rejected' (a gestão rejeitou a casa). NULL numa casa
     *    ligada, numa casa que nunca esteve no ar, e em todas as que já estavam
     *    desligadas antes desta coluna (origem desconhecida: o processo não as
     *    retoma; a gestão volta a ligá-las se for caso disso).
     *  - deactivated_by_process_id: o processo que a suspendeu, quando foi um
     *    processo. Só esse processo a pode retomar.
     *
     * Sem chaves estrangeiras: em dev a tabela pode ser MyISAM, onde não fazem
     * nada; quem lê compara o id, não confia numa cascata.
     */
    public function up(): void
    {
        Schema::table('houses', function (Blueprint $table) {
            if (! Schema::hasColumn('houses', 'deactivated_by')) {
                $table->string('deactivated_by', 20)->nullable()->after('is_active');
            }
            if (! Schema::hasColumn('houses', 'deactivated_by_process_id')) {
                $table->unsignedBigInteger('deactivated_by_process_id')->nullable()->after('deactivated_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('houses', function (Blueprint $table) {
            foreach (['deactivated_by_process_id', 'deactivated_by'] as $column) {
                if (Schema::hasColumn('houses', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
