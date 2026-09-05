<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duração AUTORITATIVA de um vídeo de módulo (LF-271, correção de segurança).
 *
 * A decisão de "visto até ao fim" (reached_end) NUNCA pode depender da duração
 * enviada pelo cliente — um pedido forjado com duration=1 concluía qualquer
 * vídeo num só POST. Passa a existir uma fonte de verdade no servidor:
 *
 *  - duration (segundos): preenchida/confirmada pelo staff no editor do módulo
 *    (Criar/Editar); é o valor preferencial.
 *  - fallback "fixar no primeiro reporte": se o staff não a definiu, o servidor
 *    fixa a primeira duração plausível reportada e trata-a a partir daí como
 *    autoritativa (ver AcademyTraineeModulesController::authoritativeDuration).
 *
 * Additiva e guardada — segura de correr em ambientes que já tenham a coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academy_module_videos') && ! Schema::hasColumn('academy_module_videos', 'duration')) {
            Schema::table('academy_module_videos', function (Blueprint $table) {
                // Segundos. Nullable: vídeos antigos sem duração conhecida usam o
                // fallback de "fixar no primeiro reporte".
                $table->float('duration')->nullable()->after('size');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('academy_module_videos') && Schema::hasColumn('academy_module_videos', 'duration')) {
            Schema::table('academy_module_videos', function (Blueprint $table) {
                $table->dropColumn('duration');
            });
        }
    }
};
