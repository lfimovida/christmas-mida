<?php

namespace App\Policies;

use App\Models\MidaMeeting;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class MidaMeetingFinancePolicy
{
    public function viewAny(User $user): Response
    {
        // André has not yet approved financial roles; invoke directly to avoid Gate::before.
        return Response::deny('O acesso financeiro às reuniões aguarda aprovação.');
    }

    public function view(User $user, MidaMeeting $meeting): Response
    {
        $access = $this->viewAny($user);

        return $access->denied() ? $access : app(MidaMeetingPolicy::class)->view($user, $meeting);
    }
}
