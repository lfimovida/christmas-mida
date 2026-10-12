<?php

namespace App\Policies;

use App\Models\MidaMeeting;
use App\Models\User;
use App\Support\MidaMeetingAccess;
use Illuminate\Auth\Access\Response;

/**
 * LF-100512 — quem vê, comanda e descarrega as reuniões da Mida.
 *
 *  • Entrar no painel (viewAny/create): os cargos de `mida_meetings_access_roles`
 *    (MidaMeetingAccess; por omissão só o CEO).
 *  • Uma reunião (view/control/artifacts): quem a pediu, ou o CEO, que vê
 *    todas. Alargar a definição a outro cargo (p.ex. Gestora de Crédito) dá-lhe
 *    o painel para as SUAS reuniões, não as atas das reuniões da administração.
 *
 * Invocada DIRETAMENTE pelo MidaMeetingController (authorizeMeeting), não pelo
 * Gate: o Gate::before do AppServiceProvider responde «sim» ao SuperAdmin antes
 * de qualquer policy, e o card diz «por omissão só o CEO». Quem quiser o
 * SuperAdmin acrescenta-o em Definições Gerais.
 */
class MidaMeetingPolicy
{
    public const SEES_ALL_ROLES = ['CEO'];

    public function viewAny(User $user): Response
    {
        return MidaMeetingAccess::allows($user)
            ? Response::allow()
            : Response::deny('Não tem acesso às reuniões da Mida.');
    }

    public function create(User $user): Response
    {
        return $this->viewAny($user);
    }

    public function view(User $user, MidaMeeting $meeting): Response
    {
        $panel = $this->viewAny($user);
        if ($panel->denied()) {
            return $panel;
        }

        $own = (int) $meeting->requested_by === (int) $user->id;
        $seesAll = $user->getRoleNames()->intersect(self::SEES_ALL_ROLES)->isNotEmpty();

        return $own || $seesAll
            ? Response::allow()
            : Response::deny('Esta reunião não foi pedida por si.');
    }

    public function control(User $user, MidaMeeting $meeting): Response
    {
        return $this->view($user, $meeting);
    }

    public function artifacts(User $user, MidaMeeting $meeting): Response
    {
        return $this->view($user, $meeting);
    }
}
