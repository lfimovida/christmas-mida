<?php

namespace App\Http\Controllers;

use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\BirthdayReminderService;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class RemindersController extends Controller
{
    /** Roles that see the whole company book. */
    private const SEE_ALL_ROLES = ['CEO', 'FinancialDirector'];

    public function anniversaries(BirthdayReminderService $service)
    {
        $user = Auth::user();
        [$scope, $canSeeAll, $showOwner] = $this->resolveScope($user);

        $clients = $service->upcoming();
        if (is_array($scope)) {
            $clients = $clients->whereIn('owner_user_id', $scope)->values();
        }

        return Inertia::render('Reminders/Anniversaries', [
            'clients'    => $clients,
            'leadDays'   => (int) config('reminders.birthday.lead_days', 7),
            'windowDays' => (int) config('reminders.birthday.upcoming_window_days', 60),
            'canSeeAll'  => $canSeeAll,
            'showOwner'  => $showOwner,
            // Pre-fill from ?search= (e.g. when opened from a birthday notification,
            // which passes the client NIF to isolate them in the list).
            'initialSearch' => (string) request('search', ''),
        ]);
    }

    public function atRisk(AtRiskPolicyService $service)
    {
        $user = Auth::user();
        [$scope, $canSeeAll, $showOwner] = $this->resolveScope($user);
        $ownerIds = is_array($scope) ? $scope : null;

        // includeCancelled: o card "Canceladas" filtra a tabela para as apólices
        // já canceladas; a vista por omissão continua a mostrar só as em risco
        // (o frontend exclui 'cancelled' sem filtro ativo).
        return Inertia::render('Reminders/AtRisk', [
            'policies'  => $service->list($ownerIds, includeCancelled: true),
            'counts'    => $service->counts($ownerIds),
            'canSeeAll' => $canSeeAll,
            'showOwner' => $showOwner,
        ]);
    }

    /**
     * Visible-owner scope for the current user:
     *   - CEO / FinancialDirector -> whole company ('all')
     *   - DE / DDJ (has a team)    -> own book + team (subtree user ids)
     *   - Consultant (no team)     -> own book only
     *
     * showOwner is true when the user sees more than just their own book, so the
     * page shows the "Consultor" column to tell whose client/policy it is.
     *
     * @return array{0: string|int[], 1: bool, 2: bool}  [scope, canSeeAll, showOwner]
     */
    private function resolveScope($user): array
    {
        if ($user->hasAnyRole(self::SEE_ALL_ROLES)) {
            return ['all', true, true];
        }

        $ids = $user->getTeamMembers()->pluck('id')->toArray();
        $ids[] = $user->id;
        $ids = array_values(array_unique($ids));

        return [$ids, false, count($ids) > 1];
    }
}
