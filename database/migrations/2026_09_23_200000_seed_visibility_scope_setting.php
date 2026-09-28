<?php

use App\Models\GeneralSetting;
use App\Support\VisibilityScope;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100309 — «âmbito de visibilidade por papel», editável em Definições Gerais.
 *
 * Por omissão o DE e o DDJ ficam na própria estrutura (regra do Francisco de
 * 23/09). `firstOrCreate`: numa instalação onde alguém já mudou o valor, a
 * escolha do negócio não é reescrita por um deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            [
                'value' => json_encode(VisibilityScope::DEFAULTS),
                'type' => 'json',
                'description' => 'Âmbito de visibilidade por cargo (organograma, dashboard Equipa, candidatos): equipa própria e superior, ou rede inteira.',
            ]
        );
    }

    public function down(): void
    {
        GeneralSetting::where('key', VisibilityScope::SETTING_KEY)->delete();
    }
};
