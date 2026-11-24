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

    /** LF-1922: the monthly limit and its alert recipients; same roles as reading (Francisco, 23/11). */
    public function update(User $user): Response
    {
        return $this->viewAny($user);
    }

    public function view(User $user, MidaMeeting $meeting): Response
    {
        $access = $this->viewAny($user);

        return $access->denied() ? $access : app(MidaMeetingPolicy::class)->view($user, $meeting);
    }
}
