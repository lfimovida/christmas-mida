<?php

namespace App\Support;

use App\Models\AcademyTrainer;
use App\Models\User;

/**
 * LF-100495 (auditoria #13 #41 #42) — âmbito dos registos da Academia nas
 * rotas do formador. A rota só diz «é formador»; QUE turma, sessão, teste ou
 * rascunho ele pode mexer é decidido no controlador: o que é dele. Quem gere a
 * Academia passa por cima.
 */
final class AcademyRecordScope
{
    /**
     * Quem gere a Academia (= linha `academia.gerir` do CapabilitiesSeeder;
     * o CapabilityParityTest compara as duas listas).
     */
    public const MANAGER_ROLES = ['AcademyDirector', 'CEO', 'SuperAdmin'];

    public static function manages(User $user): bool
    {
        return $user->hasAnyRole(self::MANAGER_ROLES);
    }

    /** Id da ficha de formador do utilizador, ou null se não tiver ficha. */
    public static function trainerId(User $user): ?int
    {
        $id = AcademyTrainer::where('user_id', $user->id)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** O registo (teste, rascunho) é deste formador: formador_id = a ficha dele. */
    public static function ownsByFormador(User $user, $formadorId): bool
    {
        $trainerId = self::trainerId($user);

        return $trainerId !== null && $formadorId !== null && (int) $formadorId === $trainerId;
    }
}
