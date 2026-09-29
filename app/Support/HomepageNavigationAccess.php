<?php

namespace App\Support;

use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\HomepageController;
use App\Models\User;

/** Audience of homepage cards whose routes allow more roles than the UI offers. */
final class HomepageNavigationAccess
{
    private const AT_RISK_POLICIES_ROLES = [
        'CEO', 'FinancialDirector', 'Consultant', 'JuniorDistrictDirector', 'TeamDirector',
    ];

    private const PERSONAL_COMMISSIONS_ROLES = [
        'Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee',
    ];

    public static function atRiskPolicies(?User $user): bool
    {
        return $user !== null
            && (bool) $user->can_access_insurance
            && in_array(self::homepageRole($user), self::AT_RISK_POLICIES_ROLES, true);
    }

    public static function personalCommissions(?User $user): bool
    {
        return $user !== null
            && in_array(self::homepageRole($user), self::PERSONAL_COMMISSIONS_ROLES, true);
    }

    public static function financialCommissions(?User $user): bool
    {
        return $user !== null
            && ComissoesController::canOpenFinancial($user)
            && in_array(self::homepageRole($user), ComissoesController::FINANCIAL_ROLES, true);
    }

    /** Generic cards are absent from the real-estate agent homepage. */
    public static function genericDocumentsCalendar(?User $user): bool
    {
        return $user !== null
            && NationalCoordinatorBlockedRoutes::allows($user)
            && self::homepageRole($user) !== 'RealEstateAgent';
    }

    private static function homepageRole(User $user): string
    {
        return HomepageController::homepageRole((string) $user->getRoleNames()->first());
    }
}
