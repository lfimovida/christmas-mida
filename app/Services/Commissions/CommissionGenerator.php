<?php

namespace App\Services\Commissions;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use Illuminate\Support\Facades\DB;
use App\Models\RoleHistory;
use App\Models\User;
use App\Support\PayFlags;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class CommissionGenerator
{
    /**
     * Quem regenerar numa geração a partir de ficheiros RVS: os utilizadores
     * tocados pelos ficheiros, os seus supervisores (até 5 níveis) e SEMPRE
     * os Coordenadores Nacionais (LF-1470: a base deles é a produção da
     * empresa inteira, por isso qualquer apólice mexida muda o seu extrato).
     * Só ficam os que têm um dos papéis com comissão. Partilhado pela página
     * (CommissionController::generateCommissionsPost) e pelo comando
     * commission:generate-from-files.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function usersAffectedByFiles(array $seedUserIds, array $commissionRoles)
    {
        $affectedUserIds = array_values(array_unique($seedUserIds));
        $currentIds = $affectedUserIds;
        for ($depth = 0; $depth < 5; $depth++) {
            $supervisorIds = User::whereIn('id', $currentIds)
                ->whereNotNull('supervisor_id')
                ->pluck('supervisor_id')
                ->toArray();
            $newIds = array_values(array_diff($supervisorIds, $affectedUserIds));
            if (empty($newIds)) break;
            $affectedUserIds = array_merge($affectedUserIds, $newIds);
            $currentIds = $newIds;
        }

        $affectedUserIds = array_values(array_unique(array_merge(
            $affectedUserIds,
            User::whereHas('roles', fn ($q) => $q->where('name', 'NationalCoordinator'))->pluck('id')->all()
        )));

        return User::whereIn('id', $affectedUserIds)
            ->whereHas('roles', function ($query) use ($commissionRoles) {
                $query->whereIn('name', $commissionRoles);
            })->get();
    }

    public function generateCommission(User $user, $month, $year)
    {
        // LF-1393 — «recebe comissões» desligado nesse mês: a pessoa não
        // recebe nada, mas as devoluções de apólices canceladas desse mês
        // continuam a ir para a dívida de cancelados (decisão por confirmar
        // pelo André: manter a dívida, zerar só o pagamento). O cálculo corre
        // e o resumo vai marcado `payout_off`; o CommissionToDBConverter zera
        // o líquido e põe a dívida = devoluções do mês.
        //
        // Uma linha já gravada com dinheiro a pagar nesse mês (gerada quando
        // estava ligado) fica como está — pergunta 1 do cartão: desligar não
        // apaga o que já foi gerado. Só se regenera o que não paga nada.
        $payoutOff = ! PayFlags::receivesCommissions($user, (int) $year, (int) $month);
        if ($payoutOff) {
            $payable = Commission::where('user_id', $user->id)
                ->where('year', $year)->where('month', $month)
                ->where(fn ($q) => $q->where('net_amount', '>', 0)->orWhere('cancellation_debt_deducted', '>', 0))
                ->exists();
            if ($payable) {
                Log::info("Skipping commission generation for user {$user->name} (#{$user->id}): «recebe comissões» desligado em {$month}/{$year} e já há uma comissão a pagar gravada (LF-1393, pergunta 1)");
                return;
            }
        }

        $currentDate = Carbon::now();

        // Use historical role at the target date, falling back to current role
        $targetDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $role = RoleHistory::commissionRoleAt($user, $targetDate);
        $commissionClasses = GenericCommissionMethods::getCommissionClasses();

        if (!isset($commissionClasses[$role])) {
            Log::info("Skipping commission generation for user {$user->name} with role: {$role} (no calculator defined)");
            return; // Skip gracefully instead of throwing error
        }

        // Instantiate the correct class dynamically
        $commissionCalculator = new $commissionClasses[$role]($user, $month, $year);

        // Ensure the class implements CommissionInterface
        if (!$commissionCalculator instanceof CommissionInterface) {
            throw new InvalidArgumentException("The class must implement CommissionInterface");
        }

        $monthYearName = Carbon::createFromDate($year, $month, 1)->format('F Y');
        // Format the output
        Log::info("Compute comission for " . $monthYearName);
        // Calculate commission
        $commissionSummary = $commissionCalculator->calculate($user, $currentDate);

        // LF-1393 (revisão #822, MED-A/MED-B) — só se devolve o que foi pago.
        // Uma devolução cuja linha original (A) só existe em comissões gravadas
        // SEM pagamento (commissions.payout_off, marcado na geração) sai do
        // resumo: nem desconta deste mês, nem vira dívida de cancelados. Decide
        // a linha gravada, nunca o interruptor de hoje: um mês gerado ligado e
        // desligado depois foi pago e continua a devolver.
        $unpaid = $this->dropRefundsOfUnpaidLines($commissionSummary, $user, (int) $month, (int) $year);
        if ($unpaid > 0) {
            $commissionSummary->commission_refund_total = round(max(0.0, $commissionSummary->commission_refund_total - $unpaid), 2);
            $newGross = round($commissionSummary->gross_commission + $unpaid, 2);
            $commissionSummary->gross_commission = $newGross;
            // O fundo de retenção acompanha o bruto reposto (a mesma regra do
            // CommissionToDBConverter para as exclusões da DF).
            $retention = BaseCommissionCalculator::computeRetentionFund(
                max(0.0, $newGross), $user->id, (int) $month, (int) $year,
                GenericCommissionMethods::getDateForLastDayOfMonth((int) $month, (int) $year)
            );
            $commissionSummary->retention_fund = round($retention, 2);
            $commissionSummary->net_amount = $newGross > 0 ? round($newGross - $retention, 2) : $newGross;
            Log::info("Devoluções de linhas nunca pagas (meses com «recebe comissões» desligado) retiradas para {$user->name} em {$month}/{$year}: {$unpaid}€ (LF-1393)");
        }

        if ($payoutOff) {
            $commissionSummary->payout_off = true;
            $commissionSummary->net_amount = 0.0;
            // MED-C: nada foi retido de um pagamento que não houve.
            $commissionSummary->retention_fund = 0.0;
            $commissionSummary->cancellation_debt_deducted = 0.0;
            $commissionSummary->cancellation_debt_created = round(max(0.0, $commissionSummary->commission_refund_total), 2);
            Log::info("«Recebe comissões» desligado para {$user->name} em {$monthYearName}: sem pagamento, dívida de cancelados {$commissionSummary->cancellation_debt_created}€ (LF-1393)");
            CommissionToDBConverter::saveToDatabase($commissionSummary, $user->id);

            return;
        }

        // If net_amount is negative, the difference represents a cancellation debt
        if ($commissionSummary->net_amount < 0) {
            $debtAmount = abs($commissionSummary->net_amount);
            $commissionSummary->cancellation_debt_created = $debtAmount;
            $commissionSummary->net_amount = 0.0; // Never pay negative to the agent
            Log::info("Cancellation debt created for user {$user->name}: {$debtAmount}€ for {$monthYearName}");
        }

        // Deduct existing cancellation debt from positive net commission
        if ($commissionSummary->net_amount > 0) {
            $existingDebt = CancellationDebtBalance::latestBalanceFor($user->id);
            if ($existingDebt > 0) {
                $deduction = min($existingDebt, $commissionSummary->net_amount);
                $commissionSummary->cancellation_debt_deducted = round($deduction, 2);
                $commissionSummary->net_amount = round($commissionSummary->net_amount - $deduction, 2);
                Log::info("Deducted {$deduction}€ from existing cancellation debt for user {$user->name} ({$monthYearName}). Remaining net: {$commissionSummary->net_amount}€");
            }
        }

        CommissionToDBConverter::saveToDatabase($commissionSummary, $user->id);

    }

    /**
     * As devoluções (linhas C) deste resumo cuja linha original ativa (A),
     * deste utilizador e desta apólice (número atual ou anterior), só existe
     * em comissões anteriores gravadas sem pagamento (payout_off). Sem
     * nenhuma linha original não se mexe (regra de sempre: a apólice pode ser
     * de antes da plataforma). Devolve o total retirado.
     */
    private function dropRefundsOfUnpaidLines(CommissionSummary $summary, User $user, int $month, int $year): float
    {
        // Sem nenhuma comissão gravada sem pagamento, tudo o que foi gerado foi pago.
        if (! Commission::where('user_id', $user->id)->where('payout_off', true)->exists()) {
            return 0.0;
        }

        $families = ['P' => ['P', 'WP'], 'WP' => ['P', 'WP'], 'T' => ['T', 'WT'], 'WT' => ['T', 'WT']];
        $details = [
            'P' => $summary->getPersonal(),
            'T' => $summary->getTeam(),
            'WP' => $summary->getPersonalWallet(),
            'WT' => $summary->getTeamWallet(),
        ];

        $removed = 0.0;
        foreach ($details as $type => $detail) {
            $removed += $detail->dropCancelledPolicies(function ($line) use ($user, $month, $year, $type, $families) {
                $policy = $line['policy'] ?? null;
                if (! $policy || (float) ($line['total_commission'] ?? 0) <= 0) {
                    return false;
                }
                $numbers = collect([$policy->number]);
                if ($policy->id) {
                    $changes = DB::table('policy_number_changes')->where('policy_id', $policy->id)->get(['old_number', 'new_number']);
                    $numbers = $numbers->merge($changes->pluck('old_number'))->merge($changes->pluck('new_number'));
                }
                $originals = CommissionPolicy::where('user_id', $user->id)
                    ->whereIn('policy_number', $numbers->filter()->unique()->values()->all())
                    ->where('status', 'A')
                    ->whereIn('type', $families[$type])
                    ->whereHas('commission', fn ($q) => $q->where(fn ($w) => $w->where('year', '<', $year)
                        ->orWhere(fn ($w2) => $w2->where('year', $year)->where('month', '<', $month))))
                    ->with('commission:id,year,month,payout_off')
                    ->get();
                if ($originals->isEmpty()) {
                    return false;
                }

                return $originals->every(fn ($row) => (bool) $row->commission->payout_off);
            });
        }

        return round($removed, 2);
    }
}
