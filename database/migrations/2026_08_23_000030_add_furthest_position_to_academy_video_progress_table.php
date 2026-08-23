<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * No-skip enforcement, server-side (LF-271).
 *
 * - furthest_position: o ponto máximo (em segundos) que o formando já viu de
 *   facto. É a fonte de verdade do bloqueio de avanço — o cliente limita o
 *   seek a este valor, MAS o servidor também o valida e nunca aceita um salto
 *   para além de furthest_position + tolerância (não é contornável por um
 *   pedido forjado).
 * - duration: duração do vídeo reportada pelo player (segundos). Usada para
 *   decidir, no servidor, quando reached_end deve passar a true
 *   (furthest_position >= duration - epsilon).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_video_progress')) {
            return;
        }

        Schema::table('academy_video_progress', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_video_progress', 'furthest_position')) {
                $table->float('furthest_position')->default(0)->after('video_id');
            }
            if (! Schema::hasColumn('academy_video_progress', 'duration')) {
                $table->float('duration')->nullable()->after('furthest_position');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('academy_video_progress')) {
            return;
        }

        Schema::table('academy_video_progress', function (Blueprint $table) {
            foreach (['furthest_position', 'duration'] as $col) {
                if (Schema::hasColumn('academy_video_progress', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
