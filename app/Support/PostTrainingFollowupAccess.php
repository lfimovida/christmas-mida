<?php

namespace App\Support;

use App\Models\User;

/**
 * Quem acompanha a pós-formação (/acompanhamento-pos-formacao) e a quem.
 *
 * LF-1710 — as três listas eram privadas no PostTrainingFollowupController e
 * uma delas estava escrita duas vezes no corpo. Vivem aqui para o controlador
 * e o fornecedor «chamada dos 30 dias» do motor «Precisa de ti» lerem a
 * MESMA regra: os administradores veem toda a gente; os superiores comerciais
 * só a sua estrutura (getAllSubordinates). A rota continua com o seu
 * `role:` (a união das duas listas).
 */
final class PostTrainingFollowupAccess
{
    /** Escrita completa (criar, enviar, registar, rever, notas). */
    public const ADMIN_ROLES = ['CEO', 'SuperAdmin', 'AcademyDirector'];

    /** Leitura, só sobre a própria estrutura. */
    public const VIEWER_ROLES = [
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NorthCoordinator',
        'SouthCoordinator',
    ];

    /** Quem é acompanhado nos 30 dias a seguir à formação. */
    public const FOLLOWED_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /** A janela: training_end_date em [hoje − 30 dias, hoje]. */
    public const WINDOW_DAYS = 30;

    public static function administers(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ADMIN_ROLES);
    }

    /** Leitor que NÃO é administrador (a regra isViewer() do controlador). */
    public static function views(?User $user): bool
    {
        return $user !== null
            && ! self::administers($user)
            && $user->hasAnyRole(self::VIEWER_ROLES);
    }

    public static function allows(?User $user): bool
    {
        return self::administers($user) || self::views($user);
    }

    /**
     * Os ids a que um leitor fica reduzido (viewerSubordinateIds); null para
     * um administrador (sem recorte).
     *
     * @return list<int>|null
     */
    public static function subordinateIds(User $user): ?array
    {
        if (! self::views($user)) {
            return null;
        }

        return $user->getAllSubordinates()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
