<?php

use App\Models\GeneralSetting;
use App\Support\VisibilityScope;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1380 — o Diretor de Operações entra na definição «âmbito de visibilidade
 * por cargo», com `rede_inteira` por omissão: é o que ele via antes de ser
 * governado no organograma e nos candidatos, que por isso ficam como estavam.
 * As Cobranças dele também não mudam: ficam no âmbito das Apólices em Risco
 * (a estrutura, AtRiskPolicyService::scopeFor) com QUALQUER valor desta
 * definição. O que o valor decide de novo é o dashboard próprio do papel
 * (LF-1380): com `rede_inteira` os separadores C's / DE's / DDJ's, Leads,
 * Crédito, Produção e Análise leem a rede. A L&F pode restringi-lo em
 * Definições Gerais.
 *
 * Mesmo desenho da migração do LF-100323 (Consultor/Formando): acrescenta só a
 * chave que ainda não está gravada. Idempotente; um valor já escolhido pelo
 * negócio nunca é reescrito. Sem esta linha gravada o valor lido seria o mesmo
 * (VisibilityScope::settings() põe o valor por omissão por baixo), mas gravado
 * fica explícito no ecrã e não muda se um dia o valor por omissão mudar.
 */
return new class extends Migration
{
    private const NEW_ROLES = ['OperationsDirector'];

    public function up(): void
    {
        $setting = GeneralSetting::firstOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            [
                'value' => json_encode(VisibilityScope::DEFAULTS),
                'type' => 'json',
                'description' => 'Âmbito de visibilidade por cargo (organograma, dashboards, candidatos): equipa própria e superior, ou rede inteira.',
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
