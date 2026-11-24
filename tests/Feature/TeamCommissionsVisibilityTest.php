<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\Supervision;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Support\HierarchyFinanceScope;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LF-1399 — o DE, o DDJ e o Coordenador Nacional veem as comissões, o estado do
 * pagamento e a carteira de quem está abaixo deles; nunca os pares, os
 * superiores nem outra equipa.
 *
 * A hierarquia da fixture:
 *
 *     CEO (com produção própria)          CN (sem supervisor)
 *     DDJ-A ─┬─ DE-A ─── C-A1 ─── C-A2    DDJ-B ─── DE-B ─── C-B1
 *            └─ DE-A2 (par do DE-A)
 *
 * C-A2 está no 2.º nível abaixo do DE-A (um consultor que supervisiona outro):
 * prova que o DE vê a estrutura inteira, a regra do LF-100264.
 *
 * Todas as asserções de âmbito são sobre o JSON (props Inertia e CSV), nunca
 * sobre o ecrã.
 */
class TeamCommissionsVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $cn;
    private User $ddjA;
    private User $deA;
    private User $deA2;
    private User $cA1;
    private User $cA2;
    private User $ddjB;
    private User $deB;
    private User $cB1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(CommissionStatusSeeder::class);

        $this->ceo = $this->person('CEO', 'Chefe Máximo');
        $this->cn = $this->person('NationalCoordinator', 'Coord Nacional');
        $this->ddjA = $this->person('JuniorDistrictDirector', 'DDJ Alfa');
        $this->deA = $this->person('TeamDirector', 'DE Alfa', $this->ddjA);
        $this->deA2 = $this->person('TeamDirector', 'DE Alfa Par', $this->ddjA);
        $this->cA1 = $this->person('Consultant', 'Consultora Alfa Um', $this->deA);
        $this->cA2 = $this->person('Consultant', 'Consultor Alfa Dois', $this->cA1);
        $this->ddjB = $this->person('JuniorDistrictDirector', 'DDJ Beta');
        $this->deB = $this->person('TeamDirector', 'DE Beta', $this->ddjB);
        $this->cB1 = $this->person('Consultant', 'Consultora Beta Vizinha', $this->deB);

        // Setembro publicado, outubro não. Valores distintos por pessoa para
        // que uma fuga apareça como número.
        GeneralSetting::publishCommissionMonth(2026, 9);
        $net = [
            'ceo' => 9001.11, 'cn' => 8001.11, 'ddjA' => 7001.11, 'deA' => 6001.11, 'deA2' => 5001.11,
            'cA1' => 101.10, 'cA2' => 202.20, 'ddjB' => 4001.11, 'deB' => 3001.11, 'cB1' => 2001.11,
        ];
        foreach ($net as $prop => $value) {
            $this->commission($this->{$prop}, 2026, 9, $value, $prop === 'cA1' ? 'paid' : 'pending-payment');
            $this->commission($this->{$prop}, 2026, 10, 77777.77, 'pending-receipt');
        }

        $this->wallet($this->cA1, 1500.25);
        $this->wallet($this->cB1, 654321.00);
        $this->wallet($this->ceo, 999999.00);
    }

    private function person(string $role, string $name, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['name' => $name, 'supervisor_id' => $supervisor?->id, 'email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function commission(User $user, int $year, int $month, float $net, string $status): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => CommissionStatus::where('slug', $status)->value('id'),
            'total_api' => 1000,
            'gross_commission' => $net,
            'retention_fund' => 0,
            'net_amount' => $net,
        ]);
    }

    private function wallet(User $owner, float $api): void
    {
        $type = InsuranceType::firstWhere('slug', 'vida-teste')
            ?? InsuranceType::forceCreate([
                'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
                'business_sector_id' => BusinessSector::where('slug', 'insurances')->value('id'),
            ]);

        Policy::create([
            'number' => 'AP-'.$owner->id, 'start_date' => now()->toDateString(), 'cancel_date' => null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id, 'policy_status_id' => PolicyStatus::firstWhere('slug', 'active')->id,
            'user_id' => $owner->id, 'current_payment_status' => 'all_paid',
        ]);
    }

    /** Sem a versão certa o Inertia responde 409 e o pedido nem chega ao controlador. */
    private function inertiaVersion(): string
    {
        return (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
    }

    private function props(TestResponse $response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    /** @return list<int> */
    private function memberIds(array $props): array
    {
        return collect($props['members'])->pluck('id')->sort()->values()->all();
    }

    private function ids(User ...$users): array
    {
        return collect($users)->pluck('id')->sort()->values()->all();
    }

    // ------------------------------------------------------------- âmbito --

    public function test_a_team_director_sees_his_whole_structure_and_nobody_else(): void
    {
        $props = $this->props($this->actingAs($this->deA)->get(route('commissions.team')));

        // Os dois níveis abaixo dele; nem ele, nem o par, nem o DDJ, nem a equipa vizinha.
        $this->assertSame($this->ids($this->cA1, $this->cA2), $this->memberIds($props));

        $byId = collect($props['members'])->keyBy('id');
        $this->assertEquals(101.10, $byId[$this->cA1->id]['months']['2026-09']['net_amount']);
        $this->assertTrue($byId[$this->cA1->id]['months']['2026-09']['is_paid']);
        $this->assertEquals(202.20, $byId[$this->cA2->id]['months']['2026-09']['net_amount']);
        $this->assertFalse($byId[$this->cA2->id]['months']['2026-09']['is_paid']);
        $this->assertEquals(1500.25, $byId[$this->cA1->id]['wallet_value']);
        $this->assertSame('DE Alfa', $byId[$this->cA1->id]['supervisor_name']);

        // Totais = soma dos membros.
        $this->assertEquals(303.30, $props['totals']['by_month']['2026-09']['net_amount']);
        $this->assertEquals(101.10, $props['totals']['by_month']['2026-09']['paid_amount']);
        $this->assertSame(2, $props['totals']['by_month']['2026-09']['people']);
        $this->assertEquals(1500.25, $props['totals']['wallet_value']);

        // Nenhum valor de fora chega à resposta.
        $json = json_encode($props);
        foreach (['9001.11', '6001.11', '5001.11', '7001.11', '2001.11', '654321', '999999', 'Vizinha', 'DE Alfa Par'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, "O DE recebeu {$leak}.");
        }
    }

    /** LF-100606: «pessoas» conta pessoas distintas, não linhas de comissão. */
    public function test_a_person_with_two_rows_in_a_month_counts_once_in_people(): void
    {
        // Segunda linha de setembro para a mesma consultora (não devia haver, mas a tabela não o impede).
        $this->commission($this->cA1, 2026, 9, 10.00, 'pending-payment');

        $props = $this->props($this->actingAs($this->deA)->get(route('commissions.team')));

        $this->assertSame(2, $props['totals']['by_month']['2026-09']['people']);
        // Os valores continuam a somar as duas linhas.
        $this->assertEquals(313.30, $props['totals']['by_month']['2026-09']['net_amount']);
        $byId = collect($props['members'])->keyBy('id');
        $this->assertEquals(111.10, $byId[$this->cA1->id]['months']['2026-09']['net_amount']);
    }

    /** LF-100606: a mesma pessoa em dois meses conta em «pessoas» nos dois meses. */
    public function test_a_person_with_rows_in_two_months_counts_in_people_in_both(): void
    {
        GeneralSetting::publishCommissionMonth(2026, 8);
        // Só a cA1 tem linha em agosto; em setembro continua com a sua linha de sempre.
        $this->commission($this->cA1, 2026, 8, 50.00, 'paid');

        $props = $this->props($this->actingAs($this->deA)->get(route('commissions.team')));

        $this->assertSame(1, $props['totals']['by_month']['2026-08']['people']);
        $this->assertSame(2, $props['totals']['by_month']['2026-09']['people']);
        $byId = collect($props['members'])->keyBy('id');
        $this->assertEquals(50.00, $byId[$this->cA1->id]['months']['2026-08']['net_amount']);
        $this->assertEquals(101.10, $byId[$this->cA1->id]['months']['2026-09']['net_amount']);
    }

    public function test_a_junior_district_director_sees_his_structures_entire(): void
    {
        $props = $this->props($this->actingAs($this->ddjA)->get(route('commissions.team')));

        $this->assertSame($this->ids($this->deA, $this->deA2, $this->cA1, $this->cA2), $this->memberIds($props));
        $this->assertEquals(6001.11 + 5001.11 + 101.10 + 202.20, $props['totals']['by_month']['2026-09']['net_amount']);
        $this->assertStringNotContainsString('654321', json_encode($props));
    }

    public function test_the_national_coordinator_sees_the_whole_production_network_without_the_ceo(): void
    {
        $props = $this->props($this->actingAs($this->cn)->get(route('commissions.team')));

        $this->assertSame(
            $this->ids($this->ddjA, $this->deA, $this->deA2, $this->cA1, $this->cA2, $this->ddjB, $this->deB, $this->cB1),
            $this->memberIds($props)
        );
        $json = json_encode($props);
        $this->assertStringNotContainsString('9001.11', $json, 'A produção do CEO não é da rede.');
        $this->assertStringNotContainsString('999999', $json);
        $this->assertStringNotContainsString('8001.11', $json, 'O próprio fica de fora.');
    }

    public function test_unpublished_months_never_reach_the_hierarchy(): void
    {
        foreach ([$this->deA, $this->ddjA, $this->cn] as $viewer) {
            $props = $this->props($this->actingAs($viewer)->get(route('commissions.team')));

            $this->assertSame(['2026-09'], collect($props['months'])->pluck('key')->all());
            $this->assertStringNotContainsString('77777', json_encode($props));
        }
    }

    // ------------------------------------------------------------ IDOR --

    public function test_a_user_id_outside_the_structure_is_a_404_on_the_page_the_json_and_the_export(): void
    {
        foreach ([$this->cB1, $this->deA2, $this->ddjA, $this->deA, $this->ceo, $this->cn] as $outsider) {
            $this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => $outsider->id]))->assertNotFound();
            $this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => $outsider->id]), [
                'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => $this->inertiaVersion(),
            ])->assertNotFound();
            $this->actingAs($this->deA)->get(route('commissions.team.export', ['user_id' => $outsider->id]))->assertNotFound();
        }
        // E um id que não existe: a mesma resposta.
        $this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => 999999]))->assertNotFound();

        // O CN também não lê o CEO por id.
        $this->actingAs($this->cn)->get(route('commissions.team', ['user_id' => $this->ceo->id]))->assertNotFound();
    }

    public function test_a_user_id_inside_the_structure_selects_only_that_person(): void
    {
        $props = $this->props($this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => $this->cA2->id])));
        $this->assertSame([$this->cA2->id], $this->memberIds($props));
        $this->assertSame($this->cA2->id, $props['selectedUserId']);

        $json = $this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => $this->cA2->id]), [
            'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => $this->inertiaVersion(),
        ])->assertOk()->json('props');
        $this->assertSame([$this->cA2->id], collect($json['members'])->pluck('id')->all());
    }

    public function test_the_export_holds_the_same_scope_as_the_page(): void
    {
        $csv = $this->actingAs($this->deA)->get(route('commissions.team.export'))->assertOk()->streamedContent();

        $this->assertStringContainsString('Consultora Alfa Um', $csv);
        $this->assertStringContainsString('Consultor Alfa Dois', $csv);
        $this->assertStringContainsString('101,10', $csv);
        $this->assertStringContainsString('1500,25', $csv);
        foreach (['Vizinha', 'DE Alfa Par', 'DDJ Alfa;', 'Chefe', '2001,11', '654321', '77777', '09/2026 líquido'] as $needle) {
            if ($needle === '09/2026 líquido') {
                $this->assertStringContainsString($needle, $csv);

                continue;
            }
            $this->assertStringNotContainsString($needle, $csv, "A exportação do DE levou {$needle}.");
        }
    }

    public function test_roles_outside_the_audience_are_refused_on_every_endpoint(): void
    {
        foreach (['Consultant', 'Coordinator', 'NorthCoordinator', 'CreditTeamManager', 'OperationsDirector', 'AdministrativeCoordinator', 'FinancialDirector', 'CEO', 'SuperAdmin'] as $role) {
            $viewer = $this->person($role, "Fora {$role}");
            // Um subordinado com comissão: se a porta abrisse, havia o que ler.
            $this->commission($this->person('Consultant', "Sub {$role}", $viewer), 2026, 9, 31337.00, 'paid');

            $page = $this->actingAs($viewer)->get(route('commissions.team'));
            $this->assertTrue($page->isRedirect(), "{$role} entrou na página.");
            $this->assertStringNotContainsString('31337', (string) $page->getContent());

            $this->actingAs($viewer)->getJson(route('commissions.team'))->assertForbidden();
            $export = $this->actingAs($viewer)->get(route('commissions.team.export'));
            $this->assertTrue($export->isRedirect(), "{$role} exportou.");
        }

        // Âncora: as mesmas três portas abrem para a audiência.
        $this->actingAs($this->deA)->getJson(route('commissions.team'))->assertOk();
    }

    /**
     * O detalhe por comissão (apólices, NIF) e o recibo NÃO se abrem com este
     * card: o JSON por id continua só do próprio, e o recibo de outra equipa
     * continua recusado.
     */
    public function test_the_per_commission_endpoints_keep_their_own_scope(): void
    {
        $sub = Commission::where('user_id', $this->cA2->id)->where('month', 9)->firstOrFail();
        $neighbour = Commission::where('user_id', $this->cB1->id)->where('month', 9)->firstOrFail();

        $this->actingAs($this->deA)->getJson(route('web.commission-summary', $sub->id))->assertNotFound();
        $this->actingAs($this->deA)->getJson(route('web.commission-summary', $neighbour->id))->assertNotFound();
        $this->actingAs($this->deA)->get('/api/commissions/'.$neighbour->id.'/receipt/view')->assertForbidden();
        $this->actingAs($this->cn)->get('/api/commissions/'.Commission::where('user_id', $this->ceo->id)->value('id').'/receipt/view')->assertForbidden();
    }

    /**
     * Revisão do #820 (MED): a árvore é a da ProductionStructure. C-A1 tem
     * supervisor_id = DE-A, mas uma linha ativa de `supervisions` põe-no
     * debaixo do DE-B — a regra das carteiras, do Ranking e do rappel. O
     * dinheiro dele (e do C-A2, que vem com ele) passa para o DE-B e sai do
     * DE-A, na página, na exportação e na Mida.
     */
    public function test_an_active_supervisions_row_beats_supervisor_id(): void
    {
        Supervision::create([
            'user_id' => $this->cA1->id, 'supervisor_id' => $this->deB->id,
            'start_date' => now()->subMonth()->toDateString(), 'end_date' => null,
        ]);
        HierarchyFinanceScope::flush();

        $this->assertSame([], $this->memberIds($this->props($this->actingAs($this->deA)->get(route('commissions.team')))));
        $this->actingAs($this->deA)->get(route('commissions.team', ['user_id' => $this->cA1->id]))->assertNotFound();
        $csv = $this->actingAs($this->deA)->get(route('commissions.team.export'))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Consultora Alfa Um', $csv);

        $this->assertSame(
            $this->ids($this->cB1, $this->cA1, $this->cA2),
            $this->memberIds($this->props($this->actingAs($this->deB)->get(route('commissions.team'))))
        );
        $this->assertContains($this->cA1->id, $this->memberIds($this->props($this->actingAs($this->ddjB)->get(route('commissions.team')))));
        $this->assertNotContains($this->cA1->id, $this->memberIds($this->props($this->actingAs($this->ddjA)->get(route('commissions.team')))));

        HierarchyFinanceScope::flush();
        $tools = app(MidaToolRegistry::class);
        $this->assertFalse($tools->execute('list_commission_months', ['user_id' => $this->cA1->id], $this->deA)['ok']);
        HierarchyFinanceScope::flush();
        $this->assertTrue($tools->execute('list_commission_months', ['user_id' => $this->cA1->id], $this->deB)['ok']);

        // Uma linha já terminada não conta: volta o supervisor_id.
        Supervision::where('user_id', $this->cA1->id)->update(['end_date' => now()->subDay()->toDateString()]);
        HierarchyFinanceScope::flush();
        $this->assertTrue(HierarchyFinanceScope::covers($this->deA, $this->cA1->id));
    }

    /**
     * Revisão do #820 (LOW): um líquido negativo sai como número (o Excel
     * soma-o), e um nome que começa por «=» continua neutralizado.
     */
    public function test_the_export_keeps_negative_nets_numeric_and_text_cells_guarded(): void
    {
        $owing = $this->person('Consultant', '=HYPERLINK("http://x")', $this->deA);
        $this->commission($owing, 2026, 9, -1234.50, 'pending-receipt');

        $csv = $this->actingAs($this->deA)->get(route('commissions.team.export'))->assertOk()->streamedContent();

        // Sem separador de milhares: «-1.234,50» levaria a plica do CsvValue.
        $this->assertStringContainsString(';-1234,50;', $csv);
        $this->assertStringNotContainsString("'-1", $csv);
        $this->assertStringNotContainsString('-1.234', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    /** O Coordenador Nacional lê a rede pela mesma regra das carteiras: o primeiro papel. */
    public function test_the_network_rule_is_the_wallets_panel_rule(): void
    {
        $this->assertTrue(HierarchyFinanceScope::readsNetwork($this->cn));
        $this->assertFalse(HierarchyFinanceScope::readsNetwork($this->deA));
        $this->assertFalse(HierarchyFinanceScope::readsNetwork($this->ddjA));
    }

    // ------------------------------------------------------- a regra única --

    public function test_the_scope_never_holds_the_viewer_peers_or_superiors(): void
    {
        $this->assertNotContains($this->deA->id, HierarchyFinanceScope::memberIds($this->deA));
        $this->assertNotContains($this->deA2->id, HierarchyFinanceScope::memberIds($this->deA));
        $this->assertNotContains($this->ddjA->id, HierarchyFinanceScope::memberIds($this->deA));
        $this->assertNotContains($this->ddjB->id, HierarchyFinanceScope::memberIds($this->ddjA));
        $this->assertSame([], HierarchyFinanceScope::memberIds($this->cA1));
        $this->assertSame([], HierarchyFinanceScope::memberIds($this->ceo));
        $this->assertSame([], HierarchyFinanceScope::memberIds(null));

        // Um ciclo na supervisor_id não pendura nem traz o superior.
        $this->ddjA->forceFill(['supervisor_id' => $this->cA2->id])->save();
        HierarchyFinanceScope::flush();
        $this->assertNotContains($this->ddjA->id, HierarchyFinanceScope::memberIds($this->deA->fresh()));
    }

    public function test_the_staff_page_offers_the_button_to_the_audience_only(): void
    {
        $this->assertTrue($this->props($this->actingAs($this->deA)->get(route('staff')))['canSeeTeamCommissions']);
        $this->assertTrue($this->props($this->actingAs($this->cn)->get(route('staff')))['canSeeTeamCommissions']);
        $this->assertFalse($this->props($this->actingAs($this->ceo)->get(route('staff')))['canSeeTeamCommissions']);
    }

    // --------------------------------------------------------------- Mida --

    public function test_mida_offers_the_page_to_the_same_roles(): void
    {
        $nav = app(MidaNavigation::class);
        foreach ([$this->deA, $this->ddjA, $this->cn] as $viewer) {
            $this->assertSame('/comissoes/equipa', $nav->resolve(['destination' => 'team_commissions'], $viewer)['navigation']['url'] ?? null);
            $this->assertStringContainsString('/comissoes/equipa', MidaSystemPrompt::platformMap($viewer));
        }
        foreach ([$this->cA1, $this->ceo] as $viewer) {
            $this->assertFalse($nav->resolve(['destination' => 'team_commissions'], $viewer)['ok']);
            $this->assertStringNotContainsString('/comissoes/equipa', MidaSystemPrompt::platformMap($viewer));
        }
        $this->assertSame(['destination' => 'team_commissions'], $nav->explicitCommand('Abre as comissões da equipa'));
        $this->assertSame(['destination' => 'commissions'], $nav->explicitCommand('Abre as comissões'));
    }

    public function test_mida_lists_a_subordinates_months_and_refuses_anyone_outside(): void
    {
        $tools = app(MidaToolRegistry::class);
        $run = fn (string $tool, array $args, User $user) => [
            ($r = $tools->execute($tool, $args, $user))['ok'], json_decode($r['content'], true),
        ];

        [$ok, $data] = $run('list_commission_months', ['user_id' => $this->cA2->id], $this->deA);
        $this->assertTrue($ok);
        $this->assertSame('Consultor Alfa Dois', $data['user']);
        $this->assertSame([9], collect($data['months'])->pluck('month')->all(), 'Só o mês publicado.');

        foreach ([$this->cB1, $this->deA2, $this->ddjA, $this->ceo] as $outsider) {
            [$ok, $data] = $run('list_commission_months', ['user_id' => $outsider->id], $this->deA);
            $this->assertFalse($ok, "A Mida deu ao DE os meses de {$outsider->name}.");
        }
        [$ok] = $run('list_commission_months', ['user_id' => $this->ceo->id], $this->cn);
        $this->assertFalse($ok);
        [$ok] = $run('list_commission_months', ['user_id' => $this->cB1->id], $this->cn);
        $this->assertTrue($ok);

        // O detalhe por apólice, o resumo e a dívida continuam do próprio.
        foreach (['list_commission_policies' => ['year' => 2026, 'month' => 9], 'get_commission_summary' => [], 'get_debt_and_retention' => []] as $tool => $args) {
            [$ok] = $run($tool, $args + ['user_id' => $this->cA1->id], $this->deA);
            $this->assertFalse($ok, "{$tool} abriu-se à estrutura.");
        }
        // Um consultor continua sem ler ninguém.
        [$ok] = $run('list_commission_months', ['user_id' => $this->cA2->id], $this->cA1);
        $this->assertFalse($ok);
    }
}
