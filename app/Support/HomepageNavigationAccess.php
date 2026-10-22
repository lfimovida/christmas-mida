<?php

namespace App\Support;

use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\HomepageController;
use App\Models\User;

/**
 * Audience of homepage cards whose routes allow more roles than the UI offers.
 *
 * Decided on the role NAME only (getRoleNames()->first(), one role per user),
 * like the rest of MidaNavigation: hasRole()/hasAnyRole() load the roles
 * relation, which the Mida eval fixture (MidaEvalGrader::fakeUser) does not
 * have. The two lists are checked against the JSX component tree by
 * MidaHomepageCardAudienceTest.
 */
final class HomepageNavigationAccess
{
    /**
     * LF-100353 (review of #651): Coordinator, NationalCoordinator and
     * OperationsDirector reach the card through «Área Comercial»
     * (TopLevel/CommercialResponsibilities). The first two own policies and
     * already got the «Apólice em risco» bell with nowhere to click; the
     * Operations Director sees the same area and already had the destination
     * through the /painel shortcuts (DashboardObjectiveShortcuts).
     */
    public const AT_RISK_POLICIES_ROLES = [
        'CEO', 'FinancialDirector', 'Consultant', 'JuniorDistrictDirector', 'TeamDirector',
        'Coordinator', 'NationalCoordinator', 'OperationsDirector',
    ];

    public const PERSONAL_COMMISSIONS_ROLES = [
        'Consultant', 'Coordinator', 'CreditTeamManager', 'JuniorDistrictDirector', 'NationalCoordinator', 'OperationsDirector', 'TeamDirector', 'Trainee',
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
        // The raw role, not the homepage one: canOpenFinancial() refuses
        // SuperAdmin, and so does the financial card.
        return $user !== null
            && in_array($user->getRoleNames()->first(), ComissoesController::FINANCIAL_ROLES, true);
    }

    /**
     * The «Centro de Leads» audience (decision of 17/09/2026, derived from the
     * homepage cards by MidaLeadCentreAudienceTest). The /painel «Leads (CRM)»
     * shortcut follows it too, so the platform offers the screen in one place
     * only to whom it offers it everywhere.
     */
    public static function leadCentre(?User $user): bool
    {
        return $user !== null
            && in_array(self::homepageRole($user), \App\Services\Mida\MidaNavigation::LEAD_CENTRE_ROLES, true);
    }

    /** Generic cards are absent from these homepages, and NationalCoordinatorBlockedRoutes refuses the pages. */
    public static function genericDocumentsCalendar(?User $user): bool
    {
        return $user !== null
            && ! in_array(self::homepageRole($user), [NationalCoordinatorBlockedRoutes::ROLE, 'RealEstateAgent'], true);
    }

    private static function homepageRole(User $user): string
    {
        return HomepageController::homepageRole((string) $user->getRoleNames()->first());
    }
}
