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
 * Regra: só se liga se NINGUÉM alterou o interruptor. `updated_by` não serve:
 * CreditSimulatorSettings::put() grava-o em todas as chaves de cada gravação
 * da página (IMT, TAEG, taxas), mesmo as que não mudaram. O histórico
 * `credit_simulator_setting_audits` (criado na mesma migração de 29/08, por
 * isso completo) regista só as chaves que mudaram em `changed_keys` (array
 * JSON): se alguma linha lá tem `simulador_publico_ativo`, alguém mexeu no
 * interruptor de propósito e fica como está.
 * Sem linha de settings não há nada a fazer: vale o default do config (ligado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credit_simulator_settings')) {
            return;
        }

        if (Schema::hasTable('credit_simulator_setting_audits') && self::switchWasChanged()) {
            return;
        }

        DB::table('credit_simulator_settings')
            ->where('key', 'simulador_publico_ativo')
            ->update(['value' => json_encode(true), 'updated_at' => now()]);
    }

    /** `changed_keys` é um array JSON em texto: compara-se o elemento exato, não um LIKE. */
    private static function switchWasChanged(): bool
    {
        return DB::table('credit_simulator_setting_audits')
            ->whereNotNull('changed_keys')
            ->pluck('changed_keys')
            ->contains(fn ($raw) => in_array('simulador_publico_ativo', (array) json_decode((string) $raw, true), true));
    }

    public function down(): void
    {
        // Sem reversão: não se sabe se a linha estava desligada de origem.
    }
};
