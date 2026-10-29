<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * LF-100326 — Coordenador(a) Norte / Sul.
 *
 * Decisão do André (24/09/2026): os coordenadores regionais entram em
 * /processos e na Academia COMO o Coordenador. Nesses ecrãs, as listas de
 * papéis do Coordenador ganham estes dois.
 *
 * Âmbito dos dados: User::getTeamMembers() não conhece os regionais (devolve
 * uma coleção vazia — tem 42 chamadores, que este card não alarga). Onde o
 * Coordenador vê «o próprio + a sua estrutura» (processos, candidatos em que
 * pode trabalhar), o regional vê o mesmo através de teamMembers(): a SUA
 * estrutura (getAllSubordinates, pela cadeia supervisor_id), nunca a rede.
 */
final class RegionalCoordinators
{
    public const ROLES = ['NorthCoordinator', 'SouthCoordinator'];

    public static function is(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ROLES);
    }

    /** getTeamMembers(), com os regionais a verem a sua estrutura como o Coordenador. */
    public static function teamMembers(User $user): Collection
    {
        return self::is($user) ? $user->getAllSubordinates() : $user->getTeamMembers();
    }

    /**
     * getTeamViewScope(), com os regionais a verem a sua estrutura como o
     * Coordenador. A equipa para VER (LF-100264); teamMembers() fica para
     * EDITAR.
     */
    public static function teamViewScope(User $user): Collection
    {
        return self::is($user) ? $user->getAllSubordinates() : $user->getTeamViewScope();
    }
}
