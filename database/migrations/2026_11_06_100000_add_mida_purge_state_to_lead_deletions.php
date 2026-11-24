<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100644 — o estado do expurgo da Mida por apagamento de lead:
 *  - mida_purged_at: o mida:reconcile-erasures já não precisa de procurar
 *    texto desta lead (sem linhas por marcar, não lê mida_messages);
 *  - mida_memory_ids: só ids das memórias por apagar depois do commit, porque
 *    os contactos da lead já não existem para voltar a procurá-las.
 *
 * As linhas existentes ficam marcadas: um deploy não pode fazer sozinho uma
 * escrita irreversível em prod. O texto dos apagamentos anteriores só sai com
 * `mida:reconcile-erasures --backlog`, com o OK do André.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_deletions', function (Blueprint $table) {
            $table->timestamp('mida_purged_at')->nullable();
            $table->text('mida_memory_ids')->nullable();
            $table->index('mida_purged_at');
        });

        DB::table('lead_deletions')->update(['mida_purged_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('lead_deletions', function (Blueprint $table) {
            $table->dropIndex(['mida_purged_at']);
            $table->dropColumn(['mida_purged_at', 'mida_memory_ids']);
        });
    }
};
