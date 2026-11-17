<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;

/**
 * LF-100512 — quem abre «Reuniões da Mida».
 *
 * Uma definição de negócio (Definições Gerais, ao lado de «Quem vê a Mida»):
 * `mida_meetings_access_roles`, a lista de cargos. Por omissão CEO e SuperAdmin; uma
 * lista gravada VAZIA quer dizer ninguém.
 *
 * Independente de `mida_visible_roles`: o painel das reuniões manda o worker
 * (outro serviço, outras chaves) e não monta o chat. Também não passa pelo
 * Gate (ver MidaMeetingPolicy): o Gate::before do AppServiceProvider deixa o
 * SuperAdmin fazer tudo; esta lista também tem de respeitar uma revogação explícita.
 *
 * Decidido pelo NOME do cargo (getRoleNames), como HomepageNavigationAccess:
 * o utilizador falso dos testes da Mida (MidaEvalGrader::fakeUser) só responde
 * a isso.
 */
final class MidaMeetingAccess
{
    public const SETTING_KEY = 'mida_meetings_access_roles';

    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin'];

    /** @return string[] */
    public static function roles(): array
    {
        $value = GeneralSetting::getValue(self::SETTING_KEY);

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return self::DEFAULT_ROLES;
        }

        return array_values(array_filter(array_map('strval', $value), fn ($r) => $r !== ''));
    }

    public static function allows(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $roles = self::roles();

        return $roles !== [] && $user->getRoleNames()->intersect($roles)->isNotEmpty();
    }
}
