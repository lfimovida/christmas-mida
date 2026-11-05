<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1598 (André, 04/11) — liga o simulador de crédito público nesta versão.
 *
 * Em runtime manda a linha `simulador_publico_ativo` de
 * `credit_simulator_settings`, não o config: a migração 2026_08_29_110000
 * semeou-a com `false` (o valor do config nessa altura), por isso mudar só o
 * config não ligava nada onde a linha já existe.
 *
 * Regra: só se liga a linha que ninguém gravou (`updated_by IS NULL`, o mesmo
 * critério que essa migração usou para o `taeg_enabled`). Gravar a página
 * Administração → Simulador de Crédito preenche `updated_by`, por isso quem
 * tiver mexido nela — a ligar ou a desligar de propósito — não é revertido.
 * Sem linha não há nada a fazer: vale o default do config (agora ligado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credit_simulator_settings')) {
            return;
        }

        DB::table('credit_simulator_settings')
            ->where('key', 'simulador_publico_ativo')
            ->whereNull('updated_by')
            ->update(['value' => json_encode(true), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Sem reversão: não se sabe se a linha estava desligada de origem.
    }
};
