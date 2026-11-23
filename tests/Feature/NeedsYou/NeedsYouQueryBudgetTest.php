<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\User;

/**
 * §6 — o orçamento de consultas: o MESMO número com 1 e com 25 linhas (sem
 * N+1) e ≤ 16 em absoluto para um consultor. O CEO é medido pela igualdade.
 */
class NeedsYouQueryBudgetTest extends NeedsYouTestCase
{
    public const MAX_QUERIES_CONSULTANT = 16;

    private function consultantRows(User $consultant, int $n, int $statusId, int $monthOffset): void
    {
        for ($i = 0; $i < $n; $i++) {
            $lead = Lead::create(['name' => "Lead {$i}", 'status' => 'novo', 'source' => 'centro_lf', 'pool_state' => 'pool', 'interest' => 'seguro']);
            $this->rawUpdate('leads', $lead->id, ['created_at' => now()->subHours(3 + $i)]);
            $this->creditProcess(['creator_id' => $consultant->id, 'stage' => 'Novo'], "Titular {$i}");
            $month = (($monthOffset + $i) % 12) + 1;
            $year = 2020 + intdiv($monthOffset + $i, 12);
            GeneralSetting::publishCommissionMonth($year, $month);
            Commission::create(['user_id' => $consultant->id, 'year' => $year, 'month' => $month, 'commission_status_id' => $statusId, 'net_amount' => 100]);
        }
    }

    private function measure(User $user): int
    {
        // Carrega os papéis fora da medição, como num pedido real (o middleware já os leu).
        $user->getRoleNames();
        $queries = $this->countQueries(fn () => $this->needsYou($user));

        return $queries;
    }

    public function test_consultant_query_count_does_not_grow_with_rows_and_stays_under_the_budget(): void
    {
        $statusId = (int) CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt'])->id;
        $consultant = $this->user('Consultant');

        $this->consultantRows($consultant, 1, $statusId, 0);
        $withOne = $this->measure($consultant);
        $result = $this->needsYou($consultant);
        $this->assertEqualsCanonicalizing(
            ['lead_in_centre', 'credit_pending_on_consultant', 'commission_receipt_due', 'monthly_commitment_unfilled'],
            $result->keys()
        );

        $this->consultantRows($consultant, 24, $statusId, 1);
        $withTwentyFive = $this->measure($consultant);
        $this->assertSame(25, $this->needsYou($consultant)->group('lead_in_centre')->count);
        $this->assertCount(3, $this->needsYou($consultant)->group('lead_in_centre')->items);

        $this->assertSame($withOne, $withTwentyFive, 'N+1: o número de consultas cresceu com as linhas.');
        $this->assertLessThanOrEqual(self::MAX_QUERIES_CONSULTANT, $withTwentyFive);
    }

    public function test_ceo_query_count_does_not_grow_with_rows(): void
    {
        $ceo = $this->user('CEO');
        $this->creditProcess(['credit_manager_id' => null, 'stage' => 'Novo']);
        $lead = Lead::create(['name' => 'L', 'status' => 'novo', 'source' => 'centro_lf', 'pool_state' => 'pool']);
        $this->rawUpdate('leads', $lead->id, ['created_at' => now()->subHours(30)]);
        $this->user('Consultant');

        $withOne = $this->measure($ceo);

        for ($i = 0; $i < 24; $i++) {
            $this->creditProcess(['credit_manager_id' => null, 'stage' => 'Novo']);
            $lead = Lead::create(['name' => "L{$i}", 'status' => 'novo', 'source' => 'centro_lf', 'pool_state' => 'pool']);
            $this->rawUpdate('leads', $lead->id, ['created_at' => now()->subHours(30)]);
            $this->user('Consultant');
        }

        $withTwentyFive = $this->measure($ceo);
        $this->assertSame($withOne, $withTwentyFive);
        $this->assertContains('credit_without_gc', $this->needsYou($ceo)->keys());
        $this->assertContains('leads_unowned_24h', $this->needsYou($ceo)->keys());
        $this->assertContains('users_without_supervisor', $this->needsYou($ceo)->keys());
    }
}
