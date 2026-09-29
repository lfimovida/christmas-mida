<?php

namespace App\Services\FeatureUsage;

use App\Http\Middleware\DashboardAccess;
use App\Models\User;
use App\Support\RouteRoleGate;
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

        $keys = Cache::remember(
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

        // LF-100124 — o gate de papel do /painel/* torna esta invariante do
        // FeatureCatalog falsa RETROATIVAMENTE: "o quadro nunca guarda uma
        // funcionalidade que o utilizador não consiga abrir, porque lá chegou
        // com um 2xx". Quem abriu /painel/carteiras antes do gate (e antes
        // toda a gente conseguia) tem a visita gravada e continuaria a ver o
        // cartão "Carteiras" durante 90 dias — a clicar num 403.
        //
        // O filtro corre FORA da cache de propósito: assim uma mudança de
        // papel vale já, em vez de esperar pela meia-noite.
        return array_values(array_filter(
            $keys,
            fn (string $key) => $this->canOpen($user, FeatureCatalog::FEATURES[$key] ?? null)
        ));
    }

    /**
     * Uma chave só fica no quadro se a rota que ela abre aceitar este
     * utilizador: as rotas do grupo /painel/* pela audiência declarada
     * (DashboardAccess::ROUTE_ROLES), as outras pelo `role:` da própria
     * declaração, quando o têm (LF-100197: /pagamentos/interno). As restantes
     * gerem o seu próprio acesso e passam.
     */
    private function canOpen(User $user, ?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }

        $roles = DashboardAccess::ROUTE_ROLES[$routeName] ?? null;
        if ($roles !== null) {
            return $user->hasAnyRole($roles);
        }

        try {
            $lists = RouteRoleGate::roleLists($routeName);
        } catch (\LogicException) {
            // Sem `role:` (ou rota desconhecida): a guarda é outra.
            return true;
        }

        foreach ($lists as $listed) {
            if (! $user->hasAnyRole($listed)) {
                return false;
            }
        }

        return true;
    }
}
