<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;

/**
 * LF-1558 — Marketing → Estúdio: quem entra e quanto pode gerar.
 *
 * Tudo isto são definições de negócio (Configurações Gerais), à maneira de
 * MidaMeetingAccess:
 *
 *  - `marketing_studio_roles`: a lista de cargos que veem o Estúdio. Por
 *    omissão CEO, SuperAdmin e Diretor(a) de Marketing; uma lista gravada
 *    VAZIA quer dizer ninguém.
 *  - `marketing_studio_monthly_quota`: imagens por pessoa e por mês civil
 *    (Lisboa). Por omissão 40.
 *  - `marketing_studio_role_quotas`: cargo => imagens/mês, para dar a um
 *    cargo mais (ou menos) do que a quota base. Quem tem vários cargos fica
 *    com a MAIOR quota entre eles.
 *  - `marketing_studio_monthly_budget_eur`: teto de custo ESTIMADO da empresa
 *    inteira por mês civil. Por omissão 50 €. 0 = nada se gera.
 *
 * Por cima de tudo, MARKETING_STUDIO_ENABLED (desligado por omissão): sem ele
 * ninguém vê o Estúdio, diga a lista o que disser.
 *
 * Decidido pelo NOME do cargo (getRoleNames), como MidaMeetingAccess: o
 * Gate::before do SuperAdmin não passa por cima de uma lista que o exclua.
 */
final class MarketingStudioAccess
{
    public const ROLES_KEY = 'marketing_studio_roles';

    public const QUOTA_KEY = 'marketing_studio_monthly_quota';

    public const ROLE_QUOTAS_KEY = 'marketing_studio_role_quotas';

    public const BUDGET_KEY = 'marketing_studio_monthly_budget_eur';

    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin', 'MarketingDirector'];

    public const DEFAULT_QUOTA = 40;

    public const DEFAULT_BUDGET_EUR = 50.0;

    public static function enabled(): bool
    {
        return (bool) config('services.marketing_studio.enabled');
    }

    /** @return string[] */
    public static function roles(): array
    {
        $value = self::json(self::ROLES_KEY);

        if (! is_array($value)) {
            return self::DEFAULT_ROLES;
        }

        return array_values(array_filter(array_map('strval', $value), fn ($r) => $r !== ''));
    }

    public static function allows(?User $user): bool
    {
        if (! $user || ! self::enabled()) {
            return false;
        }

        $roles = self::roles();

        return $roles !== [] && $user->getRoleNames()->intersect($roles)->isNotEmpty();
    }

    public static function baseQuota(): int
    {
        $value = GeneralSetting::getValue(self::QUOTA_KEY);

        return is_numeric($value) ? max(0, (int) $value) : self::DEFAULT_QUOTA;
    }

    /** @return array<string, int> cargo => imagens por mês */
    public static function roleQuotas(): array
    {
        $value = self::json(self::ROLE_QUOTAS_KEY);
        if (! is_array($value)) {
            return [];
        }

        $quotas = [];
        foreach ($value as $role => $quota) {
            if (is_string($role) && $role !== '' && is_numeric($quota)) {
                $quotas[$role] = max(0, (int) $quota);
            }
        }

        return $quotas;
    }

    /** Imagens por mês para esta pessoa: a maior quota dos seus cargos, ou a base. */
    public static function quotaFor(User $user): int
    {
        $overrides = array_intersect_key(self::roleQuotas(), array_flip($user->getRoleNames()->all()));

        return $overrides === [] ? self::baseQuota() : max($overrides);
    }

    public static function monthlyBudgetEur(): float
    {
        $value = GeneralSetting::getValue(self::BUDGET_KEY);

        return is_numeric($value) ? max(0.0, (float) $value) : self::DEFAULT_BUDGET_EUR;
    }

    private static function json(string $key): mixed
    {
        $value = GeneralSetting::getValue($key);

        return is_string($value) ? json_decode($value, true) : $value;
    }
}
