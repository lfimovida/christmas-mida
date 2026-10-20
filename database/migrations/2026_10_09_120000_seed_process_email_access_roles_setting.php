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
                // O valor de deploy 11, fixo: DEFAULT_ROLES mudou depois
                // (LF-100539, 2026_10_20_120000 junta o SuperAdmin).
                'value' => json_encode(['CEO']),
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
