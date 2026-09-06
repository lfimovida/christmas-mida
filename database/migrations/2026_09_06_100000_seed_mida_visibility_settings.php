<?php

use App\Models\GeneralSetting;
use App\Support\MidaAccess;
use Illuminate\Database\Migrations\Migration;

/**
 * Who sees the Mida assistant — a business setting, like her voice, changed in
 * Definições Gerais without a deploy.
 *
 * The default is deliberately restrictive (`roles` limited to CEO + SuperAdmin)
 * so that shipping this to production does NOT put a floating AI widget in front
 * of the whole company: someone has to widen it on purpose. Until now she was
 * visible to every logged-in user wherever MIDA_ENABLED=true.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => 'mida_visibility'],
            [
                'value' => MidaAccess::DEFAULT_MODE,
                'type' => 'string',
                'description' => 'Quem vê a Mida: todos os utilizadores, apenas os cargos escolhidos, ou ninguém.',
            ]
        );

        GeneralSetting::firstOrCreate(
            ['key' => 'mida_visible_roles'],
            [
                'value' => json_encode(MidaAccess::DEFAULT_ROLES),
                'type' => 'json',
                'description' => 'Cargos que veem a Mida quando a visibilidade está em «apenas alguns cargos».',
            ]
        );
    }

    public function down(): void
    {
        GeneralSetting::whereIn('key', ['mida_visibility', 'mida_visible_roles'])->delete();
    }
};
