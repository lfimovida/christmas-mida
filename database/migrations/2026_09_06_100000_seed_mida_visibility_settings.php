<?php

use App\Models\GeneralSetting;
use App\Support\MidaAccess;
use Illuminate\Database\Migrations\Migration;

/**
 * Who sees the Mida assistant — a business setting, like her voice, changed in
 * Definições Gerais without a deploy.
 *
 * One setting, one concept: the list of cargos that see her. Empty means nobody,
 * every cargo ticked means everybody; there is no separate on/off switch to
 * disagree with it.
 *
 * The default is deliberately narrow (MidaAccess::DEFAULT_ROLES — CEO,
 * SuperAdmin e Diretor(a) de Marketing desde 11/09) so that shipping this to
 * production does NOT put a floating AI widget in front of the whole company:
 * someone has to widen it on purpose. Until now she was visible to every
 * logged-in user wherever MIDA_ENABLED=true.
 *
 * `firstOrCreate`: numa instalação que já tem a linha gravada, a lista é de
 * quem a editou em Definições Gerais e NÃO é reescrita aqui — alargar o default
 * não pode desfazer uma escolha do negócio.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => 'mida_visible_roles'],
            [
                'value' => json_encode(MidaAccess::DEFAULT_ROLES),
                'type' => 'json',
                'description' => 'Cargos que veem a Mida. Sem cargos escolhidos, ninguém a vê.',
            ]
        );

        // An earlier shape of this branch also carried a `mida_visibility` mode
        // (all/roles/none). It was dropped before release — one list says the
        // same thing — so a machine that ran that version is cleaned up here
        // rather than left with a row nothing reads.
        GeneralSetting::where('key', 'mida_visibility')->delete();
    }

    public function down(): void
    {
        GeneralSetting::whereIn('key', ['mida_visible_roles', 'mida_visibility'])->delete();
    }
};
