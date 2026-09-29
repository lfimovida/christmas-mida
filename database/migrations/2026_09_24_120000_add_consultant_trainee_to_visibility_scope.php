<?php

use App\Models\GeneralSetting;
use App\Support\VisibilityScope;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100323 — o Consultor e o Formando entram na definição «âmbito de
 * visibilidade por cargo», restritos por omissão (decisão do André, 24/09).
 *
 * A migração do PR #384 fez `firstOrCreate` e já correu onde a linha existe,
 * por isso aqui acrescenta-se só a chave de cada papel que ainda não está
 * gravada. Idempotente: um valor já escolhido pelo negócio (para estes ou para
 * o DE/DDJ) nunca é reescrito, e correr duas vezes não muda nada.
 */
return new class extends Migration
{
    private const NEW_ROLES = ['Consultant', 'Trainee'];

    public function up(): void
    {
        $setting = GeneralSetting::firstOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            [
                'value' => json_encode(VisibilityScope::DEFAULTS),
                'type' => 'json',
                'description' => 'Âmbito de visibilidade por cargo (organograma, dashboard Equipa, candidatos): equipa própria e superior, ou rede inteira.',
            ]
        );

        $stored = json_decode((string) $setting->getRawOriginal('value'), true);
        $stored = is_array($stored) ? $stored : [];

        $changed = false;
        foreach (self::NEW_ROLES as $role) {
            if (! array_key_exists($role, $stored)) {
                $stored[$role] = VisibilityScope::DEFAULTS[$role];
                $changed = true;
            }
        }

        if ($changed) {
            $setting->forceFill(['value' => json_encode($stored)])->save();
        }
    }

    public function down(): void
    {
        $setting = GeneralSetting::where('key', VisibilityScope::SETTING_KEY)->first();
        if (! $setting) {
            return;
        }

        $stored = json_decode((string) $setting->getRawOriginal('value'), true);
        if (! is_array($stored)) {
            return;
        }

        foreach (self::NEW_ROLES as $role) {
            unset($stored[$role]);
        }
        $setting->forceFill(['value' => json_encode($stored)])->save();
    }
};
