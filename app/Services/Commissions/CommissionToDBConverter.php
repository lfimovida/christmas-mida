<?php

namespace App\Services\Commissions;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionFunding;
use App\Models\CommissionInsuranceTotal;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\CommissionFundingTotal;
use App\Models\CommissionTeamOverride;
use App\Models\User;
use App\Models\RoleHistory;
use App\Support\CommissionMonthLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Commissions\CommissionSummary;

class CommissionToDBConverter
{
    public static function saveToDatabase(CommissionSummary $commissionSummary, int $userId)
    {
        DB::transaction(function () use ($commissionSummary, $userId) {
            // LF-100421 — um mês pago nunca é regenerado. Este é o único sítio
            // que apaga linhas `commissions` (e, em cascata, os recibos): a
            // guarda repete-se aqui para apanhar qualquer entrada de geração,
            // presente ou futura, e um recibo carregado a meio de uma geração.
            // As linhas do mês ficam trancadas (FOR UPDATE) ANTES da leitura:
            // um carregamento de recibo em curso (FK para a comissão) espera
            // por ele ou faz-nos esperar, e a leitura seguinte já o vê. Sem
            // isto, um recibo ainda por confirmar escapava à guarda e ia em
            // cascata no DELETE de baixo.
            // LF-100433: forMonth usa o índice (year, month) — só este mês fica trancado.
            Commission::forMonth((int) $commissionSummary->year, (int) $commissionSummary->month)
                ->lockForUpdate()
                ->pluck('id');
            CommissionMonthLock::assertUnlocked(
                (int) $commissionSummary->year,
                (int) $commissionSummary->month,
                ['entry' => 'CommissionToDBConverter::saveToDatabase', 'target_user' => $userId],
            );

            // Delete ALL existing commissions for this user/month/year if they exist
            $existingCommissions = Commission::where('year', $commissionSummary->year)
                ->where('month', $commissionSummary->month)
                ->where('user_id', $userId)
                ->get();
            
            if ($existingCommissions->isNotEmpty()) {
                $count = $existingCommissions->count();
                $ids = $existingCommissions->pluck('id')->toArray();
                Log::info("Deleting {$count} existing commission(s) for user {$userId}, month {$commissionSummary->month}/{$commissionSummary->year} - IDs: " . implode(', ', $ids));

                // Preserve manual adjustments before deletion (they survive regeneration)
                $preservedAdjustments = \App\Models\CommissionAdjustment::whereIn('commission_id', $ids)
                    ->get()
                    ->map(fn($a) => ['description' => $a->description, 'amount' => $a->amount, 'category' => $a->category, 'created_by' => $a->created_by, 'updated_by' => $a->updated_by])
                    ->toArray();

                // Preserve commission_policies exclusions (soft-deletes) before regeneration.
                // We key them by (policy_number, type, status) so we can re-apply to the new rows,
                // AND snapshot their total_commission amounts so we can adjust the stored commission
                // totals to reflect the exclusions (the calculator runs over ALL policies and
                // produces gross/net values that INCLUDE the excluded rows — we need to subtract
                // their impact so the month list and dialog agree).
                $preservedExclusionRows = CommissionPolicy::whereIn('commission_id', $ids)
                    ->whereNotNull('excluded_at')
                    ->get();
                // `position`: a ordem da linha entre as linhas com a mesma
                // (apólice, tipo, estado) desta comissão. Uma apólice pode aparecer
                // duas vezes no mesmo balde com valores diferentes (ex.: a linha
                // normal e a de recuperação de uma reativação); a exclusão da DF
                // tem de voltar à MESMA linha, não à primeira. As linhas são
                // gravadas pela ordem do resumo, por isso a posição sobrevive à
                // regeneração enquanto o resumo tiver a mesma forma.
                // LF-100428: quando a linha traz `line_key` (o caminho que a
                // gerou), é ela que manda — a posição muda com a ordem dos
                // subordinados. `key_position` desempata linhas com a mesma chave.
                $positionOf = [];
                $keyPositionOf = [];
                $groupSizeOf = [];
                $seenPerKey = [];
                $seenPerLineKey = [];
                $groupOf = [];
                foreach (CommissionPolicy::whereIn('commission_id', $ids)->orderBy('commission_id')->orderBy('id')
                    ->get(['id', 'commission_id', 'type', 'status', 'policy_number', 'line_key']) as $cp) {
                    $key = $cp->commission_id . "\0" . $cp->type . "\0" . $cp->status . "\0" . $cp->policy_number;
                    $positionOf[$cp->id] = $seenPerKey[$key] ?? 0;
                    $seenPerKey[$key] = $positionOf[$cp->id] + 1;
                    $lineKey = $key . "\0" . ($cp->line_key ?? '');
                    $keyPositionOf[$cp->id] = $seenPerLineKey[$lineKey] ?? 0;
                    $seenPerLineKey[$lineKey] = $keyPositionOf[$cp->id] + 1;
                    $groupOf[$cp->id] = $key;
                }
                foreach ($groupOf as $cpId => $key) {
                    $groupSizeOf[$cpId] = $seenPerKey[$key];
                }
                $preservedExclusions = $preservedExclusionRows->map(fn($cp) => [
                    'policy_number' => $cp->policy_number,
                    'type' => $cp->type,
                    'status' => $cp->status,
                    'position' => $positionOf[$cp->id] ?? 0,
                    'line_key' => $cp->line_key,
                    'key_position' => $keyPositionOf[$cp->id] ?? 0,
                    'group_size' => $groupSizeOf[$cp->id] ?? 1,
                    'excluded_at' => $cp->excluded_at,
                    'excluded_by' => $cp->excluded_by,
                    'exclusion_reason' => $cp->exclusion_reason,
                ])->toArray();
                // Sum excluded amounts by status so we can adjust the commission totals.
                // LF-100100: o valor a descontar/repor de uma linha excluída é o que
                // ESTA geração calculou para essa apólice, não o total_commission
                // guardado pela geração anterior. Com o valor guardado, a primeira
                // geração depois de uma mudança (taxa, recibo novo, corte as-of)
                // deixava dinheiro fantasma — os +18,04 € de março: repunha os
                // 72,15 € antigos quando o cálculo acabava de dar 54,11 € — que só
                // desaparecia à segunda geração.
                $excludedActiveSum = self::sumRecomputedExclusions($commissionSummary, $preservedExclusions, 'A');
                $excludedCancelledSum = self::sumRecomputedExclusions($commissionSummary, $preservedExclusions, 'C');
                $excludedReversalSum = self::sumRecomputedExclusions($commissionSummary, $preservedExclusions, 'R');

                // Delete associated ledger entries (both debt_created AND commission_deduction)
                // tied to the old commissions being regenerated. Without this, the entries
                // would accumulate across regenerations, double-counting the deduction.
                $deletedDebt = CancellationDebtBalance::whereIn('commission_id', $ids)
                    ->whereIn('entry_type', ['debt_created', 'commission_deduction'])
                    ->delete();
                if ($deletedDebt > 0) {
                    Log::info("Deleted {$deletedDebt} ledger entry(ies) (debt_created + commission_deduction) for user {$userId} (commission regeneration)");
                    // Recompute balance_after for all remaining entries so the running chain
                    // stays correct before we potentially insert a new debt_created entry below.
                    CancellationDebtBalance::recalculateBalancesFor($userId);
                    Log::info("Recalculated running balances for user {$userId} after ledger deletion");
                }

                // Delete all existing commissions
                // The cascade delete on the database will handle related records
                // (commission_policies, commission_insurance_totals, commission_funding_totals)
                Commission::whereIn('id', $ids)->delete();
            }

            // APPLY EXCLUSION ADJUSTMENTS to the commissionSummary totals.
            // The calculator runs over every policy, including the ones that were previously
            // soft-deleted. To keep the stored gross/retention/net consistent with the displayed
            // values (and to make the month list, dialog, and PDF agree), we remove the excluded
            // rows' impact from the commissionSummary BEFORE creating the commission row.
            //
            // Stored `gross_commission` is already `receivable - refund`, so:
            //   - excluded ACTIVE row (agent should NOT get this commission): subtract from gross
            //   - excluded CANCELLED row (refund that should NOT apply): ADD back to gross
            //     (and subtract from commission_refund_total)
            // Retention fund is then recomputed with the cap-aware helper so João Marques, who is
            // at the 1000€ cap, correctly withholds 0 even after the exclusion adjustment.
            $excludedActive = $excludedActiveSum ?? 0.0;
            $excludedCancelled = $excludedCancelledSum ?? 0.0;
            // A reversal ('R') row ADDS to gross (mirror of 'C'), so excluding it
            // subtracts back out — the opposite sign of an excluded cancelled row.
            $excludedReversal = $excludedReversalSum ?? 0.0;
            if ($excludedActive > 0 || $excludedCancelled > 0 || $excludedReversal > 0) {
                $newGross = round(
                    $commissionSummary->gross_commission - $excludedActive + $excludedCancelled - $excludedReversal,
                    2
                );
                $commissionSummary->gross_commission = $newGross;
                $commissionSummary->commission_refund_total = round(
                    max(0, $commissionSummary->commission_refund_total - $excludedCancelled),
                    2
                );
                $newRetention = BaseCommissionCalculator::computeRetentionFund(
                    max(0, $newGross),
                    $userId,
                    (int) $commissionSummary->month,
                    (int) $commissionSummary->year
                );
                $commissionSummary->retention_fund = round($newRetention, 2);
                $commissionSummary->net_amount = round(max(0, $newGross - $newRetention), 2);
                // net_amount was just rebuilt from gross, i.e. BEFORE any debt
                // amortization. Clear the generator's deduction so the block
                // below doesn't add it back on top of a net that no longer
                // contains it.
                $commissionSummary->cancellation_debt_deducted = 0;
                // A dívida de cancelados também foi decidida pelo gerador ANTES da
                // exclusão (net negativo → dívida). Uma devolução que a DF excluiu
                // não pode continuar a criar dívida: refaz-se com a mesma regra do
                // gerador sobre o bruto já ajustado (bruto < 0 → dívida = −bruto).
                // Caso real (dev, março): a devolução excluída da 07/189367 deixava
                // 45,17 € de dívida ao DE, descontados no recibo de abril.
                $commissionSummary->cancellation_debt_created = round(max(0, -$newGross), 2);
                Log::info("Applied exclusion adjustments for user {$userId}: -{$excludedActive}€ active, +{$excludedCancelled}€ cancelled → gross {$newGross}, retention {$newRetention}, net {$commissionSummary->net_amount}");
            }

            // RECOMPUTE the cancellation debt deduction against the NOW-CLEAN ledger state.
            // CommissionGenerator reads latestBalanceFor() BEFORE this transaction runs, so
            // if the user had an old commission_deduction entry from a prior regeneration,
            // the read was against a stale balance. After we've deleted the old ledger
            // entries above, the balance reflects the true debt (imported opening minus any
            // non-regenerated recoveries/deductions), so we can compute the correct amortization.
            // Note the guard is on the PRE-debt net, not on net_amount: when the
            // generator's stale read consumed the whole month (net driven to
            // exactly 0), `net_amount > 0` was false and the recompute was
            // skipped, so a debt that had since been cleared kept eating the
            // agent's payout on every regeneration.
            $preDebtNet = round($commissionSummary->net_amount + ($commissionSummary->cancellation_debt_deducted ?? 0), 2);
            if ($preDebtNet > 0) {
                $latestEntry = CancellationDebtBalance::where('user_id', $userId)
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->first();
                $existingDebt = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                if ($existingDebt > 0) {
                    $deduction = (float) min($existingDebt, $preDebtNet);
                    $commissionSummary->cancellation_debt_deducted = round($deduction, 2);
                    $commissionSummary->net_amount = round($preDebtNet - $deduction, 2);
                } else {
                    $commissionSummary->cancellation_debt_deducted = 0;
                    $commissionSummary->net_amount = round($preDebtNet, 2);
                }
            }

            // LF-1393 — «recebe comissões» desligado no mês: depois dos acertos
            // de exclusão de cima (que recalculam líquido e dívida), volta-se a
            // impor a regra: nada a pagar, nada descontado, dívida = as
            // devoluções que ficaram (já sem as excluídas pela DF).
            if ($commissionSummary->payout_off) {
                $commissionSummary->net_amount = 0.0;
                $commissionSummary->retention_fund = 0.0;
                $commissionSummary->cancellation_debt_deducted = 0.0;
                $commissionSummary->cancellation_debt_created = round(max(0.0, $commissionSummary->commission_refund_total), 2);
            }

            // Check if commission summary has any meaningful data
            // Only count wallet if there's actual commission to receive (not just API value with locked wallet)
            $walletCommission = $commissionSummary->getPersonalWallet()->commission_receivable ?? 0;
            $hasData = $commissionSummary->total_api > 0
                || $commissionSummary->gross_commission > 0
                || $commissionSummary->net_amount > 0
                || $commissionSummary->commission_refund_total > 0
                || $commissionSummary->cancellation_debt_created > 0
                || $walletCommission > 0;

            if (!$hasData) {
                Log::info("Skipping commission creation for user {$userId}, month {$commissionSummary->month}/{$commissionSummary->year} - all values are 0");
                return;
            }

            $pendingReceiptStatus = CommissionStatus::where('slug', 'pending-receipt')->first();
            
            if (!$pendingReceiptStatus) {
                throw new \Exception("Commission status 'pending-receipt' not found. Please run database seeders.");
            }
            
            $commission = Commission::create([
                'month' => $commissionSummary->month,
                'year' => $commissionSummary->year,
                'user_id' => $userId,
                'commission_status_id' => $pendingReceiptStatus->id,
                'total_api' => $commissionSummary->total_api,
                'gross_commission' => $commissionSummary->gross_commission,
                'retention_fund' => $commissionSummary->retention_fund,
                'net_amount' => $commissionSummary->net_amount,
                'commission_refund_total' => $commissionSummary->commission_refund_total,
                'total_charged' => $commissionSummary->total_charged,
                'cancellation_debt_created' => $commissionSummary->cancellation_debt_created,
                'cancellation_debt_deducted' => $commissionSummary->cancellation_debt_deducted,
                // LF-1393 — gravada sem pagamento («recebe comissões» desligado).
                'payout_off' => $commissionSummary->payout_off,
            ]);

            // Create ledger entry if new cancellation debt was generated this month
            if ($commissionSummary->cancellation_debt_created > 0) {
                // lockForUpdate() prevents a concurrent regeneration for the same user from
                // reading a stale balance and producing an incorrect running total.
                $latestEntry = CancellationDebtBalance::where('user_id', $userId)
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->first();
                $currentDebt = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                $newBalance = $currentDebt + $commissionSummary->cancellation_debt_created;
                CancellationDebtBalance::create([
                    'user_id' => $userId,
                    'entry_type' => 'debt_created',
                    'amount' => $commissionSummary->cancellation_debt_created,
                    'balance_after' => $newBalance,
                    'description' => "Dívida de cancelados gerada em {$commissionSummary->month}/{$commissionSummary->year}",
                    'commission_id' => $commission->id,
                    'performed_by' => null,
                ]);
                Log::info("Cancellation debt ledger entry created for user {$userId}: +{$commissionSummary->cancellation_debt_created}€, balance now {$newBalance}€");
            }

            // Record deduction from existing debt balance
            if ($commissionSummary->cancellation_debt_deducted > 0) {
                $latestEntry = CancellationDebtBalance::where('user_id', $userId)
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->first();
                $currentDebt = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                $newBalance = $currentDebt - $commissionSummary->cancellation_debt_deducted;
                CancellationDebtBalance::create([
                    'user_id' => $userId,
                    'entry_type' => 'commission_deduction',
                    'amount' => -$commissionSummary->cancellation_debt_deducted,
                    'balance_after' => max(0, $newBalance),
                    'description' => "Descontado do recibo de {$commissionSummary->month}/{$commissionSummary->year}",
                    'commission_id' => $commission->id,
                    'performed_by' => null,
                ]);
                Log::info("Cancellation debt deducted for user {$userId}: -{$commissionSummary->cancellation_debt_deducted}€, balance now " . max(0, $newBalance) . "€");
            }

            Log::info("Created new commission for user {$userId}, month {$commissionSummary->month}/{$commissionSummary->year} - ID: {$commission->id}");

            // Restore preserved manual adjustments from previous commission
            if (!empty($preservedAdjustments ?? [])) {
                foreach ($preservedAdjustments as $adj) {
                    \App\Models\CommissionAdjustment::create(array_merge($adj, ['commission_id' => $commission->id]));
                }
                Log::info("Restored " . count($preservedAdjustments) . " manual adjustment(s) for commission {$commission->id}");
            }

            $user = User::where('id', $userId)->first();
            // Use historical role (same as generator) to determine which sections to save
            $targetDate = \Carbon\Carbon::createFromDate($commissionSummary->year, $commissionSummary->month, 1)->endOfMonth();
            $role = RoleHistory::commissionRoleAt($user, $targetDate);

            // Notification moved to toggleCommissionMonthPublish() — only sent when CEO/FD clicks "Publicar"
            // try {
            //     \App\Services\EmailNotificationService::send('commission_generated', [
            //         'commission_id' => $commission->id,
            //         'month' => $commissionSummary->month,
            //         'year' => $commissionSummary->year,
            //         'total_api' => $commissionSummary->total_api,
            //         'gross_commission' => $commissionSummary->gross_commission,
            //         'net_amount' => $commissionSummary->net_amount,
            //     ], $commission);
            // } catch (\Exception $e) {
            //     Log::warning('Failed to send commission generated notification: ' . $e->getMessage());
            // }

            foreach (['P', 'T', 'WP', 'WT'] as $type) {

                if (in_array($type, ['T', 'WT']) && $role == 'Consultant') {
                    continue;
                }

                if ($type === "WP" && !$user->wallet_unlocked && !$user->wallet_force_unlocked) {
                    // Still save the insurance total (for wallet API value visibility)
                    // but skip saving individual policies
                    self::saveCommissionInsuranceTotals($commission, $commissionSummary, $type);
                    continue;
                }

                if ($type === "WT" && !$user->team_wallet_unlocked) {
                    continue;
                }
                self::saveCommissionInsuranceTotals($commission, $commissionSummary, $type);
                self::savePolicies($commission, $commissionSummary, $type, $userId);
            }

            foreach (['P', 'T'] as $type) {

                if ($type === 'T' && $role == 'Consultant') {
                    continue;
                }

                self::saveCommissionFundingTotals($commission, $commissionSummary, $type);
                self::saveFundings($commission, $commissionSummary, $type, $userId);
            }

            // Save per-member team override rows (CreditTeamManager only; empty for all other roles)
            if (!$commissionSummary->getTeamOverride()->isEmpty()) {
                self::saveTeamOverrides($commission, $commissionSummary);
            }

            // Re-apply preserved exclusions to the freshly-created commission_policies rows.
            // We match by (policy_number, type, status) since IDs change on regeneration.
            if (!empty($preservedExclusions ?? [])) {
                $reapplied = 0;
                // A mesma regra que sumRecomputedExclusions() usou para a soma
                // (matchExclusionsToRows): a marcação e o valor descontado
                // apontam sempre para a mesma linha.
                $byBucket = [];
                foreach ($preservedExclusions as $exc) {
                    $byBucket[$exc['type'] . "\0" . $exc['status'] . "\0" . $exc['policy_number']][] = $exc;
                }
                foreach ($byBucket as $exclusions) {
                    $first = $exclusions[0];
                    $candidates = CommissionPolicy::where('commission_id', $commission->id)
                        ->where('policy_number', $first['policy_number'])
                        ->where('type', $first['type'])
                        ->where('status', $first['status'])
                        ->orderBy('id')
                        ->get()
                        ->values();
                    $matches = self::matchExclusionsToRows($exclusions, $candidates->pluck('line_key')->all());
                    foreach ($exclusions as $i => $exc) {
                        $row = isset($matches[$i]) ? $candidates->get($matches[$i]) : null;
                        if (!$row) {
                            Log::warning("LF-100428: exclusion of {$exc['policy_number']} ({$exc['type']}/{$exc['status']}, line " . ($exc['line_key'] ?? '-') . ") not re-applied on commission {$commission->id}: that line is no longer generated");
                            continue;
                        }
                        $row->excluded_at = $exc['excluded_at'];
                        $row->excluded_by = $exc['excluded_by'];
                        $row->exclusion_reason = $exc['exclusion_reason'];
                        $row->save();
                        $reapplied++;
                    }
                }
                Log::info("Re-applied {$reapplied}/" . count($preservedExclusions) . " exclusions for commission {$commission->id}");
            }
        });
    }

    /**
     * Total que ESTA geração produziu para as exclusões preservadas de um estado
     * ('A' ativa, 'C' anulada, 'R' reposição), lido do resumo acabado de calcular.
     *
     * Uma exclusão preservada corresponde a UMA linha de commission_policies. O
     * resumo pode ter a mesma apólice mais do que uma vez no mesmo balde (o
     * user 7 tinha a 07/189367 duas vezes em Equipa/Anuladas, 72,15 € cada, e só
     * uma estava excluída): somar todas as correspondências dava 144,30 € em vez
     * de 72,15 € (bruto 451,27 em vez de 379,12). Por isso cada exclusão lê a
     * linha fresca na SUA posição (a mesma que a reposição vai marcar), entre as
     * linhas que o conversor grava — as anuladas/repostas a 0 € não são gravadas
     * e também não contam aqui. Sem linha nessa posição, a primeira ainda não
     * usada; uma apólice que deixou de aparecer contribui 0.
     *
     * @param  array<int, array{policy_number:string,type:string,status:string}>  $preservedExclusions
     */
    private static function sumRecomputedExclusions(CommissionSummary $summary, array $preservedExclusions, string $status): float
    {
        $byKey = [];
        foreach ($preservedExclusions as $exc) {
            if (($exc['status'] ?? null) !== $status) {
                continue;
            }
            $key = ($exc['type'] ?? '') . "\0" . ($exc['policy_number'] ?? '');
            $byKey[$key][] = $exc;
        }

        $total = 0.0;
        foreach ($byKey as $key => $exclusions) {
            [$type, $policyNumber] = explode("\0", $key, 2);

            $fresh = self::freshRowsFor($summary, $type, $status)
                ->filter(fn ($row) => (string) ($row['policy']->number ?? '') === $policyNumber)
                // As mesmas linhas que savePolicies() grava.
                ->reject(fn ($row) => in_array($status, ['C', 'R'], true) && ($row['total_commission'] ?? 0) == 0)
                ->values();

            $matches = self::matchExclusionsToRows(
                $exclusions,
                $fresh->map(fn ($row) => isset($row['line_key']) ? self::storedLineKey($row['line_key']) : null)->all()
            );
            foreach ($matches as $index) {
                if ($index !== null) {
                    $total += (float) ($fresh[$index]['total_commission'] ?? 0);
                }
            }
        }

        return round($total, 2);
    }

    /**
     * Que linha fresca recebe cada exclusão preservada de UM balde (apólice,
     * tipo, estado). A soma (sumRecomputedExclusions) e a marcação (reposição
     * em saveToDatabase) chamam ambas isto, com as linhas pela mesma ordem.
     *
     * LF-100428: com `line_key` (o caminho que gerou a linha), a exclusão segue
     * a linha com a mesma chave, seja qual for a ordem ou o valor; se esse
     * caminho já não existir e o balde tinha mais do que uma linha, a exclusão
     * não passa para outra (a DF não a excluiu). Uma exclusão sem chave (linhas
     * gravadas antes do LF-100428) ou sozinha no seu balde segue a regra antiga:
     * a mesma posição, senão a primeira linha livre.
     *
     * @param  array<int, array{position?:int, line_key?:?string, key_position?:int, group_size?:int}>  $exclusions
     * @param  array<int, ?string>  $freshKeys  line_key de cada linha fresca, pela ordem gravada
     * @return array<int, int|null>  índice da exclusão => índice da linha (null = não se aplica)
     */
    private static function matchExclusionsToRows(array $exclusions, array $freshKeys): array
    {
        $freshKeys = array_values($freshKeys);
        $used = [];
        $matches = [];
        $firstFree = function (array $indexes) use (&$used): ?int {
            foreach ($indexes as $index) {
                if (!isset($used[$index])) {
                    return $index;
                }
            }
            return null;
        };

        // 1.º as que têm caminho: assim uma exclusão antiga sem chave não
        // ocupa a linha que uma com chave reconhece como sua.
        foreach ($exclusions as $i => $exc) {
            $lineKey = $exc['line_key'] ?? null;
            if ($lineKey === null || $lineKey === '') {
                continue;
            }
            $sameKey = array_keys($freshKeys, $lineKey, true);
            if ($sameKey === []) {
                continue;
            }
            $index = $sameKey[(int) ($exc['key_position'] ?? 0)] ?? null;
            if ($index === null || isset($used[$index])) {
                $index = $firstFree($sameKey);
            }
            if ($index !== null) {
                $used[$index] = true;
                $matches[$i] = $index;
            }
        }

        foreach ($exclusions as $i => $exc) {
            if (array_key_exists($i, $matches)) {
                continue;
            }
            $hasKey = ($exc['line_key'] ?? null) !== null && ($exc['line_key'] ?? '') !== '';
            if ($hasKey && (int) ($exc['group_size'] ?? 1) > 1) {
                $matches[$i] = null;
                continue;
            }
            $position = (int) ($exc['position'] ?? 0);
            $index = (array_key_exists($position, $freshKeys) && !isset($used[$position]))
                ? $position
                : $firstFree(array_keys($freshKeys));
            if ($index !== null) {
                $used[$index] = true;
            }
            $matches[$i] = $index;
        }

        ksort($matches);

        return $matches;
    }

    /** A line_key tal como fica gravada (a coluna tem 255 carateres). */
    private static function storedLineKey($lineKey): ?string
    {
        return $lineKey === null || $lineKey === '' ? null : mb_substr((string) $lineKey, 0, 255);
    }

    /**
     * As linhas acabadas de calcular de um balde do resumo ($type ∈ P/T/WP/WT,
     * $status ∈ A/C/R). Coleção vazia para um balde desconhecido.
     */
    private static function freshRowsFor(CommissionSummary $summary, string $type, string $status): \Illuminate\Support\Collection
    {
        $detail = match ($type) {
            'P' => $summary->getPersonal(),
            'T' => $summary->getTeam(),
            'WP' => $summary->getPersonalWallet(),
            'WT' => $summary->getTeamWallet(),
            default => null,
        };
        if ($detail === null) {
            return collect();
        }

        return match ($status) {
            'A' => $detail->getActivePolicies(),
            'C' => $detail->getCancelledPolicies(),
            'R' => $detail->getReversalPolicies(),
            default => collect(),
        };
    }

    private static function createCommissionInsuranceTotal(Commission $commission, $data, string $type)
    {
        CommissionInsuranceTotal::create([
            'commission_id' => $commission->id,
            'type' => $type,
            'active_api' => $data->active_api,
            'active_charged' => $data->active_charged,
            'commission_receivable' => $data->commission_receivable,
            'bonus_receivable' => $data->bonus_receivable,
            'cancelled_api' => $data->cancelled_api,
            'cancelled_charged' => $data->cancelled_charged,
            'commission_refund' => $data->commission_refund,
            'bonus_refund' => $data->bonus_refund,
        ]);
    }

    private static function saveCommissionFundingTotals(Commission $commission, CommissionSummary $summary, string $type)
    {
        $commissionSources = [
            'P' => ['type' => 'P', 'data' => $summary->getPersonalFunding()],
            'T' => ['type' => 'T', 'data' => $summary->getTeamFunding()]
        ];

        if (!isset($commissionSources[$type])) {
            return;
        }

        if (!$commissionSources[$type]['data']->isEmpty()) {
            self::createCommissionFundingTotal($commission, $commissionSources[$type]['data'], $commissionSources[$type]['type']);
        }
    }

    private static function createCommissionFundingTotal(Commission $commission, $data, string $type)
    {
        CommissionFundingTotal::create([
            'commission_id' => $commission->id,
            'type' => $type,
            'total_deed_amount' => $data->total_deed_amount,
            'commission_receivable' => $data->commission_receivable,
            'royal_receivable' => $data->royal_receivable,
        ]);
    }

    private static function saveCommissionInsuranceTotals(Commission $commission, CommissionSummary $summary, string $type)
    {
        $commissionSources = [
            'P' => ['type' => 'P', 'data' => $summary->getPersonal()],
            'T' => ['type' => 'T', 'data' => $summary->getTeam()],
            'WP' => ['type' => 'WP', 'data' => $summary->getPersonalWallet()],
            'WT' => ['type' => 'WT', 'data' => $summary->getTeamWallet()]
        ];

        if (!isset($commissionSources[$type])) {
            return;
        }

        $data = $commissionSources[$type]['data'];
        // Save if has policies OR has a wallet API value (locked wallet still shows value)
        if (!$data->isEmpty() || ($data->active_api ?? 0) > 0) {
            self::createCommissionInsuranceTotal($commission, $data, $commissionSources[$type]['type']);
        }
    }

    private static function savePolicies(Commission $commission, CommissionSummary $summary, string $type, int $userId)
    {
        $policySources = [
            'P' => ['active' => $summary->getPersonal()->getActivePolicies(), 'cancelled' => $summary->getPersonal()->getCancelledPolicies(), 'reversal' => $summary->getPersonal()->getReversalPolicies()],
            'T' => ['active' => $summary->getTeam()->getActivePolicies(), 'cancelled' => $summary->getTeam()->getCancelledPolicies(), 'reversal' => $summary->getTeam()->getReversalPolicies()],
            'WP' => ['active' => $summary->getPersonalWallet()->getActivePolicies(), 'cancelled' => $summary->getPersonalWallet()->getCancelledPolicies(), 'reversal' => $summary->getPersonalWallet()->getReversalPolicies()],
            'WT' => ['active' => $summary->getTeamWallet()->getActivePolicies(), 'cancelled' => $summary->getTeamWallet()->getCancelledPolicies(), 'reversal' => $summary->getTeamWallet()->getReversalPolicies()],
        ];


        if (!isset($policySources[$type])) {
            return;
        }

        $totalPolicies = 0;
        foreach (['active' => 'A', 'cancelled' => 'C', 'reversal' => 'R'] as $key => $status) {
            $policies = $policySources[$type][$key];
            $count = $policies->count();
            $totalPolicies += $count;
            Log::info("Commission {$commission->id}: Saving {$count} {$status} policies for type {$type}");

            foreach ($policies as $policy) {
                // Skip cancelled/reversal rows with 0 amount — they add noise to the PDF
                if (in_array($status, ['C', 'R'], true) && ($policy['total_commission'] ?? 0) == 0) {
                    continue;
                }
                self::createPolicy($commission, $policy, $status, $type, $userId);
            }
        }
        
        Log::info("Commission {$commission->id}: Saved total of {$totalPolicies} policies for type {$type}");
    }

    private static function createPolicy(Commission $commission, $policy, string $status, string $type, int $userId)
    {
        try {
            $policyDBData = $policy['policy'];
            $policyRecord = CommissionPolicy::create([
                'commission_id' => $commission->id,
                'status' => $status,
                'type' => $type,
                'policy_number' => $policyDBData->number,
                'start_date' => $policyDBData->start_date,
                'cancel_date' => $policyDBData->cancel_date,
                // Uma linha pode trazer o NIF já decidido (em branco nas linhas
                // de rede do Coordenador Nacional, LF-1470); senão, o da apólice.
                'nif' => array_key_exists('nif', $policy) ? (string) $policy['nif'] : $policyDBData->taxpayer_number,
                'insurance_type' => $policyDBData->insuranceType?->acronym ?? 'N/A',
                // Reversal ('R') rows carry a short PT note here (there is no
                // dedicated notes column) — the real payment splitting is not
                // meaningful for a devolution reversal. Real policies keep theirs.
                'payment_splitting' => $policy['payment_splitting'] ?? ($policyDBData->paymentSplitting ? $policyDBData->paymentSplitting->name : 'N/A'),
                'total_api' => $policy['total_api'],
                'total_commission' => $policy['total_commission'] ?? 0,
                'charged_base_ammount' => $policy['charged_base_ammount'] ?? 0,
                'base_api' => $policy['base_api'] ?? 0,
                'base_rate' => $policy['base_rate'] ?? 0,
                'base_commission' => $policy['base_commission'] ?? 0,
                'charged_complementary_ammount' => $policy['charged_complementary_ammount'] ?? 0,
                'complementary_api' => $policy['complementary_api'] ?? 0,
                'complementary_rate' => $policy['complementary_rate'] ?? 0,
                'complementary_commission' => $policy['complementary_commission'] ?? 0,
                'months_paid' => $policy['months_paid'] ?? 0,
                'user_id' => $userId,
                'line_key' => self::storedLineKey($policy['line_key'] ?? null),
            ]);
            
            Log::info("Commission {$commission->id}: Created policy {$policyRecord->id} - {$policyDBData->number} for user {$userId}");
        } catch (\Exception $e) {
            Log::error("Commission {$commission->id}: Error creating policy - " . $e->getMessage());
            Log::error("Policy data: " . json_encode([
                'policy_number' => $policyDBData->number ?? 'N/A',
                'commission_id' => $commission->id,
                'status' => $status,
                'type' => $type,
            ]));
            throw $e;
        }
    }


    private static function saveFundings(Commission $commission, CommissionSummary $summary, string $type, int $userId)
    {
        $fundingSources = [
            'P' => ['type' => 'P', 'data' => $summary->getPersonalFunding()->getFundings()],
            'T' => ['type' => 'T', 'data' => $summary->getTeamFunding()->getFundings()]
        ];


        if (!isset($fundingSources[$type])) {
            return;
        }

        $fundings = $fundingSources[$type]['data'];
        foreach ($fundings as $funding) {
            self::createFunding($commission, $funding, $type, $userId);
        }

    }

    private static function createFunding(Commission $commission, $funding, string $type, int $userId)
    {
        $fundingDBData = $funding['funding'];
        CommissionFunding::create([
            'commission_id' => $commission->id,
            'type' => $type,
            'number' => $fundingDBData->number,
            'deed_date' => $fundingDBData->deed_date,
            'deed_amount' => $fundingDBData->deed_amount,
            'commission_rate' => $funding['commission_rate'],
            'commission' => $funding['commission'],
            'user_id' => $userId,
        ]);
    }

    private static function saveTeamOverrides(Commission $commission, CommissionSummary $summary): void
    {
        foreach ($summary->getTeamOverride()->getMembers() as $row) {
            CommissionTeamOverride::create([
                'commission_id'   => $commission->id,
                'member_user_id'  => $row['member_user_id'],
                'member_name'     => $row['member_name'],
                'member_role'     => $row['member_role'],
                'base_amount'     => $row['base_amount'],
                'override_rate'   => $row['override_rate'],
                'override_amount' => $row['override_amount'],
            ]);
        }
    }
}
