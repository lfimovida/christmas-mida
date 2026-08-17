<?php

namespace App\Services\FeatureUsage;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ranks a user's most-visited features for the "Navegar por objetivo" cards.
 *
 * The composition is FROZEN PER DAY on purpose (client-facing decision,
 * 11 Aug): the cards may never reshuffle mid-session, so the ranking is
 * cached until midnight and today's visits only show tomorrow.
 */
class ShortcutService
{
    /** Days of history that count towards the ranking. */
    private const WINDOW_DAYS = 90;

    /**
     * More keys than any section has earned slots (max 4), so the frontend
     * can drop the ones already pinned as fixed cards and still fill up.
     */
    private const TOP = 10;

    /**
     * Feature keys ordered by use over the last 90 days, most used first.
     * Ties break towards the most recently used.
     *
     * @return string[]
     */
    public function topKeys(User $user): array
    {
        $today = Carbon::today();

        return Cache::remember(
            "shortcuts:{$user->id}:{$today->toDateString()}",
            $today->copy()->endOfDay(),
            function () use ($user, $today) {
                // Piggy-backed prune: runs once per user per day (this closure
                // is what the cache guards), keeps the table at ~90 days per
                // user without a scheduled job.
                DB::table('feature_visits')
                    ->where('user_id', $user->id)
                    ->where('day', '<', $today->copy()->subDays(self::WINDOW_DAYS))
                    ->delete();

                return DB::table('feature_visits')
                    ->where('user_id', $user->id)
                    ->whereIn('feature_key', array_keys(FeatureCatalog::FEATURES))
                    ->groupBy('feature_key')
                    ->orderByDesc(DB::raw('SUM(visits)'))
                    ->orderByDesc(DB::raw('MAX(day)'))
                    ->limit(self::TOP)
                    ->pluck('feature_key')
                    ->all();
            }
        );
    }
}
