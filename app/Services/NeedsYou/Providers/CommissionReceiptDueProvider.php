<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\Commission;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use App\Support\HomepageNavigationAccess;

/**
 * #13 «Carregar o recibo de {mês}» (quem vê as suas comissões): as MINHAS
 * comissões de um mês publicado (GeneralSetting::isCommissionMonthPublished)
 * sem recibo. Qc, recomendação a): só quando a pessoa tem de agir; o estado
 * informativo «em fecho» fica no cartão das comissões.
 */
final class CommissionReceiptDueProvider extends AbstractProvider
{
    public const SUBJECT_TYPE = 'commission_month';

    public function key(): string
    {
        return 'commission_receipt_due';
    }

    public function label(): string
    {
        return 'Recibo de comissões por carregar';
    }

    public function priority(): int
    {
        return 25;
    }

    public function appliesTo(User $user): bool
    {
        return HomepageNavigationAccess::personalCommissions($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $published = GeneralSetting::getPublishedCommissionMonths();
        if ($published === []) {
            return $this->empty();
        }

        $months = Commission::query()
            ->where('user_id', $user->id)
            ->doesntHave('receipt')
            ->where(function ($q) use ($published) {
                foreach ($published as $entry) {
                    $q->orWhere(fn ($m) => $m->where('year', (int) ($entry['year'] ?? 0))->where('month', (int) ($entry['month'] ?? 0)));
                }
            })
            ->orderBy('year')->orderBy('month')
            ->get(['year', 'month'])
            ->map(fn ($c) => [(int) $c->year, (int) $c->month])
            ->unique(fn ($ym) => $ym[0] * 100 + $ym[1])
            ->values();

        if ($months->isEmpty()) {
            return $this->empty();
        }

        $items = $months->take($limit)->map(function (array $ym) {
            [$year, $month] = $ym;
            $name = Thresholds::monthName($month);

            return new NeedsYouItem(
                key: $this->key(),
                title: "Carregar o recibo de {$name}",
                subtitle: "As comissões de {$name} foram publicadas.",
                actionLabel: 'Carregar',
                url: route('comissoes'),
                subjectType: self::SUBJECT_TYPE,
                subjectId: $year * 100 + $month,
            );
        })->all();

        return $this->group($months->count(), $items, route('comissoes'));
    }
}
