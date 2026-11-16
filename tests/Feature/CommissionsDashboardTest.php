<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionFunding;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\Supervision;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1492 — painel de comissões pagas / por pagar, global e por processo.
 *
 * Os critérios do card: para um mês com um extrato pago e um por pagar o
 * painel mostra os dois totais certos; um consultor não vê o painel; um
 * coordenador vê só a sua estrutura; um processo com comissão paga aparece
 * como pago na vista por processo.
 */
class CommissionsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $paid;
    private int $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->paid = $this->commissionStatusId('paid', 'Pago');
        $this->pending = $this->commissionStatusId('pending-receipt', 'Pendente de Recibo');
    }

    private function commissionStatusId(string $slug, string $name): int
    {
        $s = CommissionStatus::where('slug', $slug)->first();
        if (! $s) {
            $s = new CommissionStatus();
            $s->forceFill(['slug' => $slug, 'name' => $name])->save();
        }

        return $s->id;
    }

    private function user(string $role, ?User $supervisor = null): User
    {
        $u = User::factory()->create(['email_verified_at' => now(), 'supervisor_id' => $supervisor?->id]);
        $u->assignRole($role);

        return $u->fresh();
    }

    private function statement(User $user, int $year, int $month, bool $paid, float $net): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => $paid ? $this->paid : $this->pending,
            'total_api' => 0,
            'gross_commission' => $net,
            'retention_fund' => 0,
            'net_amount' => $net,
        ]);
    }

    private function line(Commission $c, string $number, float $amount, string $type = 'P'): void
    {
        CommissionFunding::create([
            'commission_id' => $c->id,
            'type' => $type,
            'number' => $number,
            'deed_date' => '2026-09-10',
            'deed_amount' => 150000,
            'commission_rate' => 0.01,
            'commission' => $amount,
            'user_id' => $c->user_id,
        ]);
    }

    private function page(User $viewer, array $query = [])
    {
        return $this->actingAs($viewer)->get(route('commissions.dashboard', $query + ['from' => '2026-01', 'to' => '2026-12']));
    }

    public function test_a_month_with_one_paid_and_one_unpaid_statement_shows_both_totals(): void
    {
        $a = $this->user('Consultant');
        $b = $this->user('Consultant');
        $paid = $this->statement($a, 2026, 9, true, 1000);
        // O valor é o «Total Líquido» do recibo: líquido + acertos.
        CommissionAdjustment::create(['commission_id' => $paid->id, 'description' => 'acerto', 'amount' => 50, 'category' => 'correction', 'created_by' => $a->id]);
        $this->statement($b, 2026, 9, false, 300);
        $this->statement($b, 2026, 8, false, 70);

        $this->page($this->user('CEO'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Comissoes/Painel')
                ->has('months', 2)
                ->where('months.0.period', '2026-09')
                ->where('months.0.paid_total', 1050)
                ->where('months.0.paid_count', 1)
                ->where('months.0.unpaid_total', 300)
                ->where('months.0.unpaid_count', 1)
                ->where('months.1.period', '2026-08')
                ->where('totals.paid', 1050)
                ->where('totals.unpaid', 370)
                ->where('canOpenStatements', true));
    }

    public function test_a_process_with_paid_commission_appears_as_paid_and_a_split_one_as_partial(): void
    {
        $consultant = $this->user('Consultant');
        $director = $this->user('TeamDirector');
        $paidSt = $this->statement($consultant, 2026, 9, true, 500);
        $openSt = $this->statement($director, 2026, 9, false, 200);
        $this->line($paidSt, 'LFS.09.001', 400);
        $this->line($paidSt, 'LFS.09.002', 100);
        $this->line($openSt, 'LFS.09.002', 60, 'T');
        $this->line($openSt, 'LFS.09.003', 140, 'T');

        $this->page($this->user('FinancialDirector'))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('processes', 3)
                ->where('processes', function ($rows) {
                    $by = collect($rows)->keyBy('number');

                    return $by['LFS.09.001']['state'] === 'paid'
                        && (float) $by['LFS.09.001']['paid'] === 400.0
                        && (float) $by['LFS.09.001']['unpaid'] === 0.0
                        && $by['LFS.09.002']['state'] === 'partial'
                        && (float) $by['LFS.09.002']['generated'] === 160.0
                        && (float) $by['LFS.09.002']['unpaid'] === 60.0
                        && count($by['LFS.09.002']['statements']) === 2
                        && $by['LFS.09.003']['state'] === 'unpaid';
                }));
    }

    public function test_a_consultant_and_other_roles_outside_the_audience_cannot_open_it(): void
    {
        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'SuperAdmin', 'CreditManager', 'OperationsDirector'] as $role) {
            $response = $this->page($this->user($role));
            $this->assertTrue(
                in_array($response->status(), [403, 404], true) || $response->isRedirect(),
                "{$role} entrou no painel ({$response->status()})"
            );
            if ($response->isRedirect()) {
                $this->assertStringNotContainsString('painel', (string) $response->headers->get('Location'));
            }
        }
    }

    public function test_a_coordinator_sees_only_his_structure_and_only_published_months(): void
    {
        $coordinator = $this->user('Coordinator');
        $mine = $this->user('Consultant', $coordinator);
        $other = $this->user('Consultant');
        $this->line($this->statement($mine, 2026, 9, true, 100), 'LFS.09.010', 100);
        $this->line($this->statement($other, 2026, 9, false, 900), 'LFS.09.011', 900);
        $this->statement($mine, 2026, 10, false, 5); // mês por publicar
        GeneralSetting::publishCommissionMonth(2026, 9);

        $this->page($coordinator)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('months', 1)
                ->where('months.0.period', '2026-09')
                ->where('totals.paid', 100)
                ->where('totals.unpaid', 0)
                ->has('processes', 1)
                ->where('processes.0.number', 'LFS.09.010')
                ->where('canOpenStatements', false)
                ->where('people', fn ($people) => collect($people)->pluck('id')->contains($mine->id)
                    && ! collect($people)->pluck('id')->contains($other->id)));

        // IDOR: pedir a pessoa de fora pelo filtro não a traz.
        $this->page($coordinator, ['user_id' => $other->id])
            ->assertInertia(fn (AssertableInertia $p) => $p->has('months', 0)->has('processes', 0));
    }

    public function test_regional_coordinators_enter_scoped(): void
    {
        foreach (['NorthCoordinator', 'SouthCoordinator'] as $role) {
            $boss = $this->user($role);
            $this->statement($this->user('Consultant'), 2026, 9, true, 999);
            GeneralSetting::publishCommissionMonth(2026, 9);

            $this->page($boss)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 0));
        }
    }

    /**
     * Revisão do #831: a estrutura é a ProductionStructure, com a linha ativa
     * de `supervisions` antes do `supervisor_id`. Um consultor mudado de
     * coordenador por `supervisions` aparece ao novo e desaparece do antigo.
     */
    public function test_the_structure_follows_the_active_supervision_before_the_supervisor_fk(): void
    {
        $old = $this->user('Coordinator');
        $new = $this->user('Coordinator');
        $moved = $this->user('Consultant', $old);
        Supervision::create(['user_id' => $moved->id, 'supervisor_id' => $new->id, 'start_date' => '2025-01-01']);
        $this->statement($moved, 2026, 9, true, 321);
        GeneralSetting::publishCommissionMonth(2026, 9);

        $this->page($new)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 321));
        $this->page($old)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 0));
    }

    /**
     * Decisão (card LF-1492): o Coordenador Nacional vê as MESMAS pessoas que
     * a vista de comissões da hierarquia (#820) e o painel de carteiras: a rede
     * de produção (Consultor, DE, DDJ) sem o CEO — também quando o CEO produz
     * com o papel de Consultor —, sem ele próprio e sem quem não é da rede,
     * mesmo que esteja abaixo dele.
     */
    public function test_the_national_coordinator_sees_the_whole_network_but_not_the_ceo(): void
    {
        $nc = $this->user('NationalCoordinator');
        $this->statement($this->user('Consultant'), 2026, 9, true, 100);
        $this->statement($this->user('TeamDirector'), 2026, 9, true, 20);
        // O CEO que também é Consultor está na rede pelos papéis: só a
        // exclusão do CEO (ProductionScope) o tira.
        $ceo = $this->user('CEO');
        $ceo->assignRole('Consultant');
        $this->statement($ceo, 2026, 9, true, 5000);
        $this->statement($this->user('FinancialDirector'), 2026, 9, true, 7000);
        // Abaixo dele mas fora da rede de produção: fica de fora, como no #820.
        $this->statement($this->user('NorthCoordinator', $nc), 2026, 9, true, 800);
        $this->statement($nc, 2026, 9, true, 3);
        GeneralSetting::publishCommissionMonth(2026, 9);

        $this->page($nc)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 120));
    }

    public function test_role_and_person_filters_and_a_bogus_role_does_not_break_the_page(): void
    {
        $consultant = $this->user('Consultant');
        $director = $this->user('TeamDirector');
        $this->statement($consultant, 2026, 9, true, 100);
        $this->statement($director, 2026, 9, true, 40);
        $ceo = $this->user('CEO');

        $this->page($ceo, ['role' => 'TeamDirector'])->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 40));
        $this->page($ceo, ['user_id' => $consultant->id])->assertInertia(fn (AssertableInertia $p) => $p->where('totals.paid', 100));
        $this->page($ceo, ['role' => 'NaoExiste'])->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('months', 0));
        // Um período fora do formato cai nos últimos 12 meses em vez de rebentar.
        $this->actingAs($ceo)->get(route('commissions.dashboard', ['from' => 'xx', 'to' => '2026-13']))->assertOk();
    }

    public function test_the_commissions_pages_link_to_the_dashboard_only_for_its_audience(): void
    {
        $this->actingAs($this->user('FinancialDirector'))->get(route('commissions.financial'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenCommissionsDashboard', true));
        $this->actingAs($this->user('Consultant'))->get(route('comissoes'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenCommissionsDashboard', false));
        $this->actingAs($this->user('Coordinator'))->get(route('comissoes'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenCommissionsDashboard', true));
    }

    /**
     * LF-100932 — o painel liga o número do processo só quando o detalhe abre
     * para quem vê o painel (o âmbito de /processos, não o dos extratos). No
     * DEV o coordenador via o link de /processos/por-id/38 e levava um 404.
     */
    public function test_a_coordinator_gets_a_link_only_for_processes_he_can_open(): void
    {
        $coordinator = $this->user('Coordinator');
        $mine = $this->user('Consultant', $coordinator);
        $outsider = $this->user('Consultant');
        $st = $this->statement($mine, 2026, 9, true, 300);
        $this->line($st, 'LFS.09.020', 100);
        $this->line($st, 'LFS.09.021', 200);
        $visible = Proposal::factory()->credit()->create(['creator_id' => $mine->id]);
        $hidden = Proposal::factory()->credit()->create(['creator_id' => $outsider->id]);
        Funding::create(['number' => 'LFS.09.020', 'deed_date' => '2026-09-10', 'deed_amount' => 150000, 'proposal_id' => $visible->id]);
        Funding::create(['number' => 'LFS.09.021', 'deed_date' => '2026-09-10', 'deed_amount' => 150000, 'proposal_id' => $hidden->id]);
        GeneralSetting::publishCommissionMonth(2026, 9);

        $linkOf = fn (User $viewer) => collect($this->page($viewer)->assertOk()->viewData('page')['props']['processes'])
            ->pluck('proposal_id', 'number');

        $links = $linkOf($coordinator);
        $this->assertSame($visible->id, (int) $links['LFS.09.020']);
        $this->assertNull($links['LFS.09.021'], 'um processo que o coordenador não abre fica em texto');

        // O link que fica abre mesmo; o que saiu é o que dava 404.
        $this->actingAs($coordinator)->get(route('process.detail.by-id', $visible->id))->assertRedirect();
        $this->actingAs($coordinator)->get(route('process.detail.by-id', $hidden->id))->assertNotFound();

        // O CEO vê tudo: os dois continuam ligados.
        $ceoLinks = $linkOf($this->user('CEO'));
        $this->assertSame($visible->id, (int) $ceoLinks['LFS.09.020']);
        $this->assertSame($hidden->id, (int) $ceoLinks['LFS.09.021']);
    }
}
