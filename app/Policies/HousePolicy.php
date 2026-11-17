<?php

namespace App\Policies;

use App\Models\House;
use App\Models\User;
use App\Support\HousingManagementAccess;
use Illuminate\Auth\Access\Response;

/**
 * Quem mexe em que casa da Gestão de Imóveis (/admin/imoveis) — LF-100348.
 *
 * A rota já só deixa entrar os papéis de HousingManagementAccess. Dentro dela
 * havia duas classes de utilizador e o controlador só as distinguia na
 * listagem (o agente via só as suas casas) e na aprovação. Editar, gravar,
 * apagar, activar/desactivar e os documentos aceitavam o id de QUALQUER casa:
 * um Agente Imobiliário apagava a casa de outro agente ou punha no ar uma
 * casa pendente sem aprovação.
 *
 * Regras (as que a interface já desenhava, agora recusadas no servidor):
 *
 *  • Gestão — os papéis de HousingManagementAccess menos o Agente
 *    Imobiliário (a mesma lista que approve()/reject() já usavam): todas as
 *    casas, todas as acções, incluindo aprovar, rejeitar e activar.
 *  • Agente Imobiliário — só as casas de que é o agente (`agent_id`): abre,
 *    edita (o update() manda as alterações de uma casa aprovada para
 *    aprovação), gere os documentos, e pode DESACTIVAR. Não apaga (a lista
 *    nunca lhe mostrou o botão), não aprova, e não ACTIVA: pôr uma casa no ar
 *    é a aprovação, e essa é da gestão.
 *
 * Um só sítio para a regra; o controlador pergunta aqui em cada acção.
 */
class HousePolicy
{
    /** A gestão: quem aprova, rejeita, activa e apaga. */
    public static function managerRoles(): array
    {
        return array_values(array_diff(HousingManagementAccess::ROLES, ['RealEstateAgent']));
    }

    public static function isManager(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::managerRoles());
    }

    public static function isOwningAgent(?User $user, House $house): bool
    {
        return $user !== null
            && $user->hasRole('RealEstateAgent')
            && $house->agent_id !== null
            && (int) $house->agent_id === (int) $user->id;
    }

    /** Abrir o formulário, gravar, gerir documentos. */
    public function update(User $user, House $house): Response
    {
        return self::isManager($user) || self::isOwningAgent($user, $house)
            ? Response::allow()
            : Response::deny('Esta casa não pertence a si.');
    }

    public function delete(User $user, House $house): Response
    {
        return self::isManager($user)
            ? Response::allow()
            : Response::deny('Apenas gestores podem eliminar casas.');
    }

    /**
     * O interruptor activo/inactivo. Desactivar (tirar do ar) pode o agente
     * dono; activar é da gestão.
     */
    public function toggleActive(User $user, House $house): Response
    {
        if (self::isManager($user)) {
            return Response::allow();
        }

        if (! self::isOwningAgent($user, $house)) {
            return Response::deny('Esta casa não pertence a si.');
        }

        return $house->is_active
            ? Response::allow()
            : Response::deny('Apenas gestores podem ativar casas.');
    }

    /**
     * LF-100650 — «Manter desligada» uma casa que um processo suspendeu: a
     * gestão fica com a decisão e o processo deixa de a poder retomar. Só a
     * gestão (o agente dono pode tirar do ar, não vetar o processo).
     */
    public function keepOff(User $user, House $house): Response
    {
        return self::isManager($user)
            ? Response::allow()
            : Response::deny('Apenas gestores podem manter casas desligadas.');
    }

    public function approve(User $user, House $house): Response
    {
        return self::isManager($user)
            ? Response::allow()
            : Response::deny('Apenas gestores podem aprovar ou rejeitar casas.');
    }
}
