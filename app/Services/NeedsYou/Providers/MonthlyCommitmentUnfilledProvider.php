<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\PerformanceAnalysis;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use App\Support\MonthlyCommitmentAccess;

/**
 * #14 «Compromisso de {mês}» → Preencher (os papéis cuja página inicial liga a
 * análise de desempenho pessoal: MonthlyCommitmentAccess). Qb, recomendação
 * a): o mês CORRENTE, até ser submetido (o formulário só grava o corrente).
 */
final class MonthlyCommitmentUnfilledProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'monthly_commitment_unfilled';
    }

    public function label(): string
    {
        return 'Compromisso mensal por preencher';
    }

    public function priority(): int
    {
        return 35;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return MonthlyCommitmentAccess::allows($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $now = $this->now();
        $submitted = PerformanceAnalysis::query()
            ->where('user_id', $user->id)
            ->forMonth((int) $now->year, (int) $now->month)
            ->whereNotNull('submitted_at')
            ->exists();

        if ($submitted) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: 'Compromisso de ' . Thresholds::monthName((int) $now->month),
            subtitle: 'Seguros, crédito, recrutamentos e consentimentos.',
            actionLabel: 'Preencher',
            url: route('performance.analysis.personal'),
            dueAt: $now->copy()->endOfMonth(),
            subjectType: 'commitment_month',
            subjectId: (int) $now->year * 100 + (int) $now->month,
        ));
    }
}
