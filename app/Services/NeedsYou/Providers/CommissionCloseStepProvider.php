<?php

namespace App\Services\NeedsYou\Providers;

use App\Http\Controllers\DashboardController;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\RvsSync;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use App\Services\NeedsYou\Support\Thresholds;

/**
 * #12 «Fecho de {mês} · passo k de 6» (CEO / Direção Financeira).
 *
 * Qa, recomendação a): seis passos — 1 Atualizar Real Vida · 2 Marcar
 * escriturados · 3 Gerar · 4 Publicar · 5 Recibos · 6 Pagar — sobre o MÊS
 * ANTERIOR até estar todo pago. Os passos 2–6 são os de
 * DashboardController::close (as mesmas consultas); o 1 é a existência de uma
 * sincronização RVS para esse mês. Para no primeiro passo por fazer: é esse o
 * botão. Tudo pago → nada. Nunca liga a dashboard.close (experimental).
 */
final class CommissionCloseStepProvider extends AbstractProvider
{
    public const STEPS = 6;

    public function key(): string
    {
        return 'commission_close_step';
    }

    public function label(): string
    {
        return 'Fecho do mês das comissões';
    }

    public function priority(): int
    {
        return 5;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return $user->hasAnyRole(DashboardController::FINANCIAL_CLOSE_ROLES);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $month = $this->now()->startOfMonth()->subMonth();
        [$year, $m] = [(int) $month->year, (int) $month->month];
        $name = Thresholds::monthName($m);
        $subject = ['subjectType' => 'commission_close', 'subjectId' => $year * 100 + $m];

        // 1. Real Vida do mês
        if (! RvsSync::where('year', $year)->where('month', $m)->exists()) {
            // Nunca houve sincronização nem comissões: o fecho nunca começou
            // nesta instalação, não há nada por fechar — sem linha (LF-1687).
            if (! RvsSync::query()->exists() && ! Commission::query()->exists()) {
                return $this->empty();
            }

            return $this->step(1, "Atualizar dados da Real Vida de {$name}", null, 'Atualizar', route('rvs.sync'), $subject);
        }

        // 2. Escriturados por marcar (uma fila, sem filtro de data: DashboardController::close)
        $awaiting = Proposal::where('business_sector_id', CreditSide::CREDIT_SECTOR_ID)
            ->where('stage', 'Escriturado')
            ->whereNotIn('id', Funding::whereNotNull('proposal_id')->select('proposal_id'))
            ->count();
        if ($awaiting > 0) {
            return $this->step(2, "Marcar os escriturados de {$name}", $this->plural($awaiting, 'escritura por marcar', 'escrituras por marcar'), 'Marcar', route('financial.escriturados'), $subject);
        }

        // 3. Gerar
        $monthly = fn () => Commission::forMonth($year, $m);
        if ($monthly()->count() < 1) {
            return $this->step(3, "Gerar as comissões de {$name}", null, 'Gerar', route('commissions.generate'), $subject);
        }

        // 4. Publicar
        if (! GeneralSetting::isCommissionMonthPublished($year, $m)) {
            return $this->step(4, "Publicar as comissões de {$name}", null, 'Publicar', route('commissions.financial'), $subject);
        }

        // 5. Recibos
        $withoutReceipt = $monthly()->doesntHave('receipt')->count();
        if ($withoutReceipt > 0) {
            return $this->step(5, "Recibos de {$name} em falta", $this->plural($withoutReceipt, 'recibo por receber', 'recibos por receber'), 'Rever', route('commissions.financial'), $subject);
        }

        // 6. Pagar
        $paidStatusId = CommissionStatus::where('slug', 'paid')->value('id');
        $unpaid = $paidStatusId === null
            ? $monthly()->count()
            : $monthly()->where(fn ($q) => $q->where('commission_status_id', '!=', $paidStatusId)->orWhereNull('commission_status_id'))->count();
        if ($unpaid > 0) {
            return $this->step(6, "Pagar as comissões de {$name}", $this->plural($unpaid, 'comissão por pagar', 'comissões por pagar'), 'Pagar', route('commissions.financial'), $subject);
        }

        return $this->empty();
    }

    /** @param  array{subjectType: string, subjectId: int}  $subject */
    private function step(int $k, string $title, ?string $detail, string $action, string $url, array $subject): NeedsYouGroup
    {
        $subtitle = 'Fecho · passo ' . $k . ' de ' . self::STEPS . ($detail ? ' · ' . $detail : '');

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $title,
            subtitle: $subtitle,
            actionLabel: $action,
            url: $url,
            subjectType: $subject['subjectType'],
            subjectId: $subject['subjectId'],
        ));
    }
}
