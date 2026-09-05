<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1145 — the covers the Mapa de Simulações asks Real Vida for when it quotes
 * our life insurance, as backoffice settings (a change must not need a deploy).
 * Defaults reproduce the GCs' manual quotes (ITP 60% + Doenças Graves, capital
 * following the loan). See GeneralSetting::lifeQuoteOptions().
 */
return new class extends Migration
{
    private const KEYS = [
        'life_quote_itp60' => 'Seguro de vida do Mapa de Simulações: incluir a cobertura Invalidez Total e Permanente 60% (Real Vida). Ligado = o que as GCs enviam hoje aos clientes.',
        'life_quote_doencas_graves' => 'Seguro de vida do Mapa de Simulações: incluir a cobertura Doenças Graves (Real Vida). Ligado = o que as GCs enviam hoje aos clientes.',
        'life_quote_update_capital' => 'Seguro de vida do Mapa de Simulações: capital seguro atualizado todos os anos com o capital em dívida do empréstimo (desligado = capital fixo no montante inicial).',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key => $description) {
            if (DB::table('general_settings')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('general_settings')->insert([
                'key' => $key,
                'value' => 'true',
                'type' => 'boolean',
                'description' => $description,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('general_settings')->whereIn('key', array_keys(self::KEYS))->delete();
    }
};
