<?php

use App\Models\GeneralSetting;
use App\Support\ProcessEmailAccess;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100454 (deploy 11) — quem vê a caixa de email, uma definição de negócio
 * em Admin → Definições, mudada sem deploy (como «Quem vê a Mida»).
 *
 * O email dos processos vai para produção LIGADO, mas por omissão só o CEO o
 * vê (ProcessEmailAccess::DEFAULT_ROLES): o CEO experimenta-o e alarga a lista
 * a CreditManager/CreditTeamManager quando quiser.
 *
 * `firstOrCreate`: uma lista já gravada é de quem a editou e não é reescrita.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => ProcessEmailAccess::SETTING_KEY],
            [
                'value' => json_encode(ProcessEmailAccess::DEFAULT_ROLES),
                'type' => 'json',
                'description' => 'Cargos que veem a caixa de email. Sem cargos escolhidos, ninguém a vê.',
            ]
        );
    }

    public function down(): void
    {
        GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->delete();
    }
};
