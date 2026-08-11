<?php

namespace App\Http\Middleware;

use App\Services\FeatureUsage\FeatureCatalog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Feeds the feature_visits counters behind the dynamic "Navegar por objetivo"
 * cards. Appended to the whole web group, so it must stay close to free:
 *
 *  - handle() does nothing — all work happens in terminate(), after the
 *    response has gone out, so no page gets slower for the counting;
 *  - only page GETs whose route name is in FeatureCatalog count. Everything
 *    else exits on an array lookup;
 *  - Cache::add() is the throttle: one increment per user + feature per
 *    lf.feature_visit_throttle seconds (default 10 min), so an F5 burst on
 *    one page cannot inflate its score. Set to 0 in a local .env to test.
 *
 * Counting on ARRIVAL (2xx response) rather than on click means the counters
 * can never hold a feature the user cannot open — they just opened it.
 */
class CountFeatureVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // Partial reloads re-request props of a page the user is already on
        // (e.g. switching report cards on Apólices em Risco) — interaction
        // within a feature, not a new arrival at it.
        if (! $request->isMethod('GET') || $request->hasHeader('X-Inertia-Partial-Data')) {
            return;
        }

        $user = $request->user();
        if (! $user || ! $response->isSuccessful()) {
            return;
        }

        $key = FeatureCatalog::keyForRoute($request->route()?->getName());
        if ($key === null) {
            return;
        }

        $throttle = (int) config('lf.feature_visit_throttle', 600);
        if ($throttle > 0 && ! Cache::add("fv:{$user->id}:{$key}", 1, $throttle)) {
            return;
        }

        DB::table('feature_visits')->upsert(
            [[
                'user_id'     => $user->id,
                'feature_key' => $key,
                'day'         => now()->toDateString(),
                'visits'      => 1,
            ]],
            ['user_id', 'feature_key', 'day'],
            ['visits' => DB::raw('visits + 1')],
        );
    }
}
