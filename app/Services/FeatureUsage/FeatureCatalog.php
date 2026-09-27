<?php

namespace App\Services\FeatureUsage;

/**
 * The features that can appear as "Navegar por objetivo" cards, keyed by the
 * stable identifier stored in feature_visits.feature_key.
 *
 * This is an ALLOWLIST in both directions:
 *  - CountFeatureVisit only counts arrivals at these routes — the dashboard,
 *    homepage, notifications and every other page stay uncounted because they
 *    are not here, not because of a second exclusion list;
 *  - ShortcutService only ever returns keys from this set, so a route renamed
 *    out of the catalog silently stops appearing instead of breaking cards.
 *
 * The frontend holds its own key → {title, route} map (NavigatePerObjective):
 * this side needs route names for counting, that side needs Ziggy calls for
 * rendering. Keep the two key sets in sync when adding a feature.
 *
 * Only page GETs belong here. Counting happens on arrival at the page, which
 * also guarantees the scoreboard never holds a feature the user cannot open —
 * they reached it with a 2xx, so they had access.
 */
class FeatureCatalog
{
    /** feature_key => route name */
    public const FEATURES = [
        'simulate'          => 'simulate',
        'simulations'       => 'simulations.index',
        'proposal-review'   => 'proposal.review',
        'processes'         => 'processes',
        'real-estate-processes' => 'real-estate.processes',
        'leads'             => 'dashboard.leads',
        'leads-crm'         => 'leads.index',
        'charges'           => 'dashboard.charges',
        'at-risk'           => 'reminders.at-risk',
        'anniversaries'     => 'reminders.anniversaries',
        'calendar'          => 'calendar',
        'documents'         => 'documents',
        'ranking'           => 'ranking.index',
        'staff'             => 'staff',
        'performance'       => 'performance.analysis.personal',
        'commissions'       => 'comissoes',
        'internal-payments' => 'payments.internal',
        'wallets'           => 'dashboard.wallets',
    ];

    /** route name => feature_key, for the middleware's O(1) lookup. */
    public static function keyForRoute(?string $routeName): ?string
    {
        static $byRoute = null;
        $byRoute ??= array_flip(self::FEATURES);

        return $routeName !== null ? ($byRoute[$routeName] ?? null) : null;
    }
}
