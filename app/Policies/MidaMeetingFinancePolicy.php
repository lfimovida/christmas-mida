<?php

namespace App\Policies;

use App\Models\MidaMeeting;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class MidaMeetingFinancePolicy
{
    public function viewAny(User $user): Response
    {
        // Provisório: CEO + SuperAdmin, pendente de validação pelo André; chamar sem Gate::before.
        return $user->getRoleNames()->intersect(['CEO', 'SuperAdmin'])->isNotEmpty()
            ? Response::allow()
            : Response::deny('Não tem acesso financeiro às reuniões da Mida.');
    }

    public function view(User $user, MidaMeeting $meeting): Response
    {
        $access = $this->viewAny($user);

        return $access->denied() ? $access : app(MidaMeetingPolicy::class)->view($user, $meeting);
    }
}
