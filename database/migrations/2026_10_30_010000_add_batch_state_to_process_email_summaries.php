<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1550 (revisão MED-2 do #787) — o resumo de um dia de processo com mais de
 * um lote corre depois da resposta: a linha fica «pending» (sem texto) com o
 * progresso, e «completed» com a cobertura (que emails ficaram de fora, por id).
 * As linhas que já existem são resumos completos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_email_summaries', function (Blueprint $table) {
            $table->text('summary')->nullable()->change();
            $table->string('status', 16)->default('completed')->after('summary');
            $table->uuid('generation')->nullable()->after('status');
            $table->json('coverage')->nullable()->after('generation');
        });
    }

    public function down(): void
    {
        DB::table('process_email_summaries')->whereNull('summary')->delete();
        Schema::table('process_email_summaries', function (Blueprint $table) {
            $table->dropColumn(['status', 'generation', 'coverage']);
            $table->text('summary')->nullable(false)->change();
        });
    }
};
