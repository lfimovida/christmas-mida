<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\RvsSync;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use App\Support\RouteRoleGate;

/**
 * #18 «Atualizar dados da Real Vida» (CEO / Direção Financeira): a última
 * sincronização RVS é mais velha do que Thresholds::RVS_STALE_DAYS. A regra de
 * entrada é a da rota rvs.sync (RouteRoleGate), como o cartão da página
 * inicial (routeAccess.rvsSync).
 */
final class RvsSyncStaleProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'rvs_sync_stale';
    }

    public function label(): string
    {
        return 'Dados da Real Vida por atualizar';
    }

    public function priority(): int
    {
        return 8;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return RouteRoleGate::allows($user, 'rvs.sync');
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $latest = $this->carbon(RvsSync::max('created_at'));
        $days = $latest === null ? null : $this->daysSince($latest);

        if ($days !== null && $days < Thresholds::RVS_STALE_DAYS) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: 'Atualizar dados da Real Vida',
            subtitle: $days === null ? 'Ainda sem nenhuma sincronização.' : 'Última atualização ' . $this->agoDays($days) . '.',
            actionLabel: 'Atualizar',
            url: route('rvs.sync'),
            severity: ($days === null || $days >= Thresholds::RVS_STALE_DAYS * 2) ? NeedsYouItem::SEVERITY_LATE : NeedsYouItem::SEVERITY_NORMAL,
            subjectType: 'rvs_sync',
            subjectId: 0,
        ));
    }
}
