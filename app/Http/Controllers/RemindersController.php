<?php

namespace App\Http\Controllers;

use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\BirthdayReminderService;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class RemindersController extends Controller
{
    /** Roles that see the whole company book; everyone else sees only their own. */
    private const SEE_ALL_ROLES = ['CEO', 'FinancialDirector'];

    public function anniversaries(BirthdayReminderService $service)
    {
        $user = Auth::user();
        $seeAll = $user->hasAnyRole(self::SEE_ALL_ROLES);

        $clients = $service->upcoming();
        if (! $seeAll) {
            $clients = $clients->where('owner_user_id', $user->id)->values();
        }

        return Inertia::render('Reminders/Anniversaries', [
            'clients'    => $clients,
            'leadDays'   => (int) config('reminders.birthday.lead_days', 7),
            'windowDays' => (int) config('reminders.birthday.upcoming_window_days', 60),
            'canSeeAll'  => $seeAll,
            // Pre-fill from ?search= (e.g. when opened from a birthday notification,
            // which passes the client NIF to isolate them in the list).
            'initialSearch' => (string) request('search', ''),
        ]);
    }

    public function atRisk(AtRiskPolicyService $service)
    {
        $user = Auth::user();
        $seeAll = $user->hasAnyRole(self::SEE_ALL_ROLES);
        $ownerId = $seeAll ? null : $user->id;

        return Inertia::render('Reminders/AtRisk', [
            'policies' => $service->list($ownerId, includeCancelled: false),
            'counts'   => $service->counts($ownerId),
            'canSeeAll' => $seeAll,
        ]);
    }
}
