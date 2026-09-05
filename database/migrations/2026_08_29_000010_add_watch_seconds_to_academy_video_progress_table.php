<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orçamento CUMULATIVO de tempo real por linha de progresso (LF-271, correção
 * de segurança do no-skip).
 *
 * O teto de avanço anterior era `furthest_position + (agora - updated_at) +
 * folga`: incremental, e por isso cada reporte aceite ganhava a folga inteira
 * outra vez. Vários reportes no mesmo segundo (o "walk") avançavam ~8s cada um a
 * custo zero — medido: 40 pedidos em 0s de relógio davam +316s de vídeo, ~5x mais
 * depressa do que ver. O comentário do código dizia que isto estava impedido; não
 * estava.
 *
 * `watch_seconds` guarda o tempo real já CREDITADO a esta linha. A posição
 * aceite passa a estar limitada por `watch_seconds + folga` (teto ABSOLUTO), e o
 * crédito só cresce com tempo real decorrido entre reportes aceites. Percorrer
 * uma hora de vídeo volta a custar ~uma hora.
 *
 * Aditiva e guardada — segura de correr em ambientes que já tenham a coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academy_video_progress') && ! Schema::hasColumn('academy_video_progress', 'watch_seconds')) {
            Schema::table('academy_video_progress', function (Blueprint $table) {
                $table->float('watch_seconds')->default(0)->after('furthest_position');
            });
        }

        // Linhas existentes: o orçamento é semeado com o ponto máximo já visto,
        // para não invalidar o progresso honesto de quem já anda a ver (elas não
        // podem "ganhar" nada com isto — o orçamento nunca fica acima da posição
        // que já lhes tinha sido aceite).
        if (Schema::hasTable('academy_video_progress') && Schema::hasColumn('academy_video_progress', 'watch_seconds')) {
            DB::table('academy_video_progress')
                ->whereColumn('watch_seconds', '<', 'furthest_position')
                ->update(['watch_seconds' => DB::raw('furthest_position')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('academy_video_progress') && Schema::hasColumn('academy_video_progress', 'watch_seconds')) {
            Schema::table('academy_video_progress', function (Blueprint $table) {
                $table->dropColumn('watch_seconds');
            });
        }
    }
};
