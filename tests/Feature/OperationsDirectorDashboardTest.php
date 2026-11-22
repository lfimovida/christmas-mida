<?php

namespace Tests\Feature;

use App\Http\Middleware\DashboardAccess;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\Proposal;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Support\VisibilityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1380 — o dashboard do Diretor de Operações.
 *
 * Até aqui o papel caía no dashboard de Consultor. Agora tem o seu
 * (OperationsDirectorDashboard.jsx): C's / DE's / DDJ's, Pessoal, Leads,
 * Cobranças, Crédito, Produção e Análise. O ÂMBITO de tudo isto é a definição
 * «âmbito de visibilidade por cargo» (VisibilityScope), por omissão
 * `rede_inteira`.
 *
 * Os dados foram escolhidos para que cada defeito se veja: a estrutura do
 * Diretor de Operações e um consultor ALHEIO (sem superior) têm valores
 * diferentes em tudo — API 1 234 contra 5 678, escritura 150 000 contra
 * 987 654, recibo em atraso 40 contra 500, 1 cancelamento contra 2 — de modo
 * que «só a estrutura», «só o alheio» e «os dois» dão três números distintos.
 */
class OperationsDirectorDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $od;
    private User $ownDe;     // DE abaixo do Diretor de Operações
    private User $ownC;      // consultor abaixo desse DE
    private User $ownDdj;    // DDJ abaixo do Diretor de Operações
    private User $foreignC;  // consultor sem superior (fora da estrutura)
    private User $foreignDe; // DE sem superior (fora da estrutura)
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['OperationsDirector', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'NationalCoordinator', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste',
            'rv_code' => 'VT',
        ]);

        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        $this->od = $this->user('Diretora de Operações', 'OperationsDirector');
        $this->ownDe = $this->user('DE da Estrutura', 'TeamDirector', $this->od);
        $this->ownC = $this->user('Consultor da Estrutura', 'Consultant', $this->ownDe);
        $this->ownDdj = $this->user('DDJ da Estrutura', 'JuniorDistrictDirector', $this->od);
        $this->foreignC = $this->user('Consultor Alheio', 'Consultant');
        $this->foreignDe = $this->user('DE Alheio', 'TeamDirector');

        // Produção (seguros): API deste mês.
        $this->policy($this->ownC, 1234);
        $this->policy($this->foreignC, 5678);
        // Análise: cancelamentos deste mês (1 da estrutura, 2 alheios).
        $this->policy($this->ownC, 10, now()->toDateString());
        $this->policy($this->foreignC, 10, now()->toDateString());
        $this->policy($this->foreignC, 10, now()->toDateString());
        // Produção (financiamentos) e Crédito: escrituras deste mês, cada uma
        // ligada a um processo Escriturado (é o que o top do Crédito lê).
        $this->deed($this->ownC, 150000, $this->creditProcess($this->ownC, 'Escriturado'));
        $this->deed($this->foreignC, 987654, $this->creditProcess($this->foreignC, 'Escriturado'));
        // Crédito: processos pendentes (1 da estrutura, 2 alheios).
        $this->creditProcess($this->ownC, 'Documentos em validação');
        $this->creditProcess($this->foreignC, 'Documentos em validação');
        $this->creditProcess($this->foreignC, 'Documentos em validação');
        // Análise: reativações deste mês (1 de uma apólice da estrutura, 2 de
        // apólices alheias). As apólices levam um cancelamento do ano passado
        // só para ficarem fora da Produção, dos contadores de C's e dos
        // cancelamentos deste ano — o que se mede aqui é a reativação.
        $lastYear = now()->subYear()->toDateString();
        $this->reactivation($this->policy($this->ownC, 7, $lastYear));
        $this->reactivation($this->policy($this->foreignC, 7, $lastYear));
        $this->reactivation($this->policy($this->foreignC, 7, $lastYear));
        // Cobranças: recibos em atraso.
        $this->receipt($this->ownC, 'POL-ESTRUTURA', 40);
        $this->receipt($this->foreignC, 'POL-ALHEIA', 500);
        // Leads.
        $this->lead($this->ownC, 'Lead da Estrutura');
        $this->lead($this->foreignC, 'Lead Alheia');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function user(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_interno' => true,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, float $api, ?string $cancel = null): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '13/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->toDateString(),
            'cancel_date' => $cancel,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function deed(User $owner, float $amount, ?Proposal $process = null): Funding
    {
        static $n = 0;

        return Funding::create([
            'number' => 'LFS.13.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => now()->toDateString(),
            'deed_amount' => $amount,
            'user_id' => $owner->id,
            'proposal_id' => $process?->id,
        ]);
    }

    /** Um processo de crédito submetido por $creator, sem Responsável. */
    private function creditProcess(User $creator, string $stage): Proposal
    {
        return Proposal::factory()->credit()->stage($stage)->create([
            'creator_id' => $creator->id,
            'assigned_id' => null,
        ]);
    }

    private function reactivation(Policy $policy): PolicyStatusHistory
    {
        return PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'reactivated',
            'effective_date' => now()->toDateString(),
        ]);
    }

    private function receipt(User $owner, string $policyNumber, float $premium): RvsSnapshotReceipt
    {
        return RvsSnapshotReceipt::create([
            'report' => 'overdue',
            'receipt_number' => $policyNumber . '-1',
            'policy_number' => $policyNumber,
            'owner_user_id' => $owner->id,
            'premium_total' => $premium,
            'days_overdue' => 45,
        ]);
    }

    private function lead(User $owner, string $name): Lead
    {
        return Lead::create([
            'source' => 'manual',
            'name' => $name,
            'phone' => '912653866',
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner->id,
        ]);
    }

    private function setOdScope(string $value): void
    {
        $current = VisibilityScope::settings();
        $current['OperationsDirector'] = $value;
        GeneralSetting::updateOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            ['value' => json_encode($current), 'type' => 'json']
        );
    }

    /** As props da página, como array. */
    private function props(User $viewer, string $route, array $query = []): array
    {
        $props = [];
        $this->actingAs($viewer)->get(route($route, $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $page->component('Dashboard/Index');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function memberIds(array $props): array
    {
        $ids = array_map(fn ($m) => $m['id'], $props['resultados']['team']['members']);
        sort($ids);

        return $ids;
    }

    private function monthValue(array $series): float
    {
        return (float) $series[now()->month - 1];
    }

    // ------------------------------------------------------------------
    // Aterra no próprio dashboard
    // ------------------------------------------------------------------

    public function test_o_diretor_de_operacoes_aterra_no_seu_dashboard_e_nao_no_de_consultor(): void
    {
        $props = $this->props($this->od, 'dashboard');

        $this->assertSame('OperationsDirector', $props['role']);
        $this->assertSame('people', $props['reference']);
        // Pessoal é a produção PRÓPRIA: a estrutura não entra aqui.
        $this->assertSame($this->od->id, $props['resultados']['viewer_id']);
        $this->assertSame(0, $props['resultados']['policies']['aprovadas']);

        // O Index manda este papel para o componente dele, não para o de
        // Consultor (o ramo por omissão).
        $index = file_get_contents(resource_path('js/Pages/Dashboard/Index.jsx'));
        $this->assertMatchesRegularExpression(
            '/role === "OperationsDirector" && \(\s*<OperationsDirectorDashboard/',
            $index
        );
        $this->assertMatchesRegularExpression(
            '/"CreditManager", "OperationsDirector"\]\.includes\(role\) && \(\s*<ConsultantDashboard/',
            $index
        );
    }

    // ------------------------------------------------------------------
    // Âmbito por omissão: rede inteira
    // ------------------------------------------------------------------

    public function test_por_omissao_a_definicao_e_rede_inteira_e_tudo_e_a_rede(): void
    {
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::settingFor('OperationsDirector'));
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($this->od));

        $cs = $this->props($this->od, 'dashboard.cs');
        $this->assertContains($this->ownC->id, $this->memberIds($cs));
        $this->assertContains($this->foreignC->id, $this->memberIds($cs));
        $this->assertTrue($cs['resultados']['team']['network']);
        $this->assertSame(2, $cs['resultados']['policies']['aprovadas']);

        $des = $this->props($this->od, 'dashboard.des');
        $this->assertSame([$this->ownDe->id, $this->foreignDe->id], $this->memberIds($des));

        $production = $this->props($this->od, 'dashboard.production');
        $this->assertSame(6912.0, $this->monthValue($production['resultados']['production']['insurance']['yearly']));
        $this->assertSame(1137654.0, $this->monthValue($production['resultados']['production']['funding']['yearly']));
        $this->assertNull($production['resultados']['scope']);

        // Cobranças: a estrutura com QUALQUER valor da definição (revisão
        // LF-1380, F3) — o âmbito das Apólices em Risco, como em main.
        $charges = $this->props($this->od, 'dashboard.charges');
        $this->assertSame(1, $charges['resultados']['cards']['overdue']['policies']);
        $this->assertSame(40.0, (float) $charges['resultados']['cards']['overdue']['amount']);
        $this->assertSame(
            'das apólices da tua carteira e das da tua equipa (4 pessoas ao todo)',
            $charges['resultados']['scope_label']
        );

        $leads = $this->props($this->od, 'dashboard.leads');
        $this->assertSame(2, $leads['resultados']['kpis']['total']);
        $this->assertSame('Todas as leads da L&F', $leads['resultados']['scope_label']);

        $analyse = $this->props($this->od, 'dashboard.analyse');
        $this->assertSame(3.0, $this->monthValue($analyse['resultados']['dash']['cancelados']));
        // Decisão 5 de 20/09: as Emissões na Real Vida ficam só no CEO.
        $this->assertSame([], $analyse['resultados']['bignumbers']);

        $credit = $this->props($this->od, 'dashboard.credit');
        $this->assertSame(2, $credit['resultados']['fundings']['total']);
        $this->assertSame(1137654.0, (float) $credit['resultados']['fundings']['total_amount']);
    }

    // ------------------------------------------------------------------
    // propria_estrutura: só a subárvore
    // ------------------------------------------------------------------

    public function test_com_propria_estrutura_cada_separador_e_so_a_estrutura(): void
    {
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        // Separadores de estrutura: âncora positiva primeiro.
        $cs = $this->props($this->od, 'dashboard.cs');
        $this->assertSame([$this->ownC->id], $this->memberIds($cs));
        $this->assertNotContains($this->foreignC->id, $this->memberIds($cs));
        $this->assertFalse($cs['resultados']['team']['network']);
        $this->assertSame(1, $cs['resultados']['policies']['aprovadas']);

        $des = $this->props($this->od, 'dashboard.des');
        $this->assertSame([$this->ownDe->id], $this->memberIds($des));

        $ddjs = $this->props($this->od, 'dashboard.ddjs');
        $this->assertSame([$this->ownDdj->id], $this->memberIds($ddjs));

        // Produção: 1 234 de API e 150 000 de escrituras — nada do alheio.
        $production = $this->props($this->od, 'dashboard.production');
        $this->assertSame(1234.0, $this->monthValue($production['resultados']['production']['insurance']['yearly']));
        $this->assertSame(150000.0, $this->monthValue($production['resultados']['production']['funding']['yearly']));
        $this->assertStringContainsString('da tua estrutura', $production['resultados']['scope']['who']);

        // Cobranças: o recibo de 40, não o de 500.
        $charges = $this->props($this->od, 'dashboard.charges');
        $this->assertSame(1, $charges['resultados']['cards']['overdue']['policies']);
        $this->assertSame(40.0, (float) $charges['resultados']['cards']['overdue']['amount']);
        $this->assertStringContainsString('da tua equipa', $charges['resultados']['scope_label']);

        // Leads.
        $leads = $this->props($this->od, 'dashboard.leads');
        $this->assertSame(1, $leads['resultados']['kpis']['total']);
        $this->assertStringStartsWith('Tu e a tua equipa', $leads['resultados']['scope_label']);

        // Análise: 1 cancelamento da estrutura, não 3.
        $analyse = $this->props($this->od, 'dashboard.analyse');
        $this->assertSame(1.0, $this->monthValue($analyse['resultados']['dash']['cancelados']));
        $this->assertSame(1, array_sum($analyse['resultados']['weeks']['cancelados']));
        $this->assertStringContainsString('da tua estrutura', $analyse['resultados']['scope']['who']);

        // Crédito: a escritura da estrutura.
        $credit = $this->props($this->od, 'dashboard.credit');
        $this->assertSame(1, $credit['resultados']['fundings']['total']);
        $this->assertSame(150000.0, (float) $credit['resultados']['fundings']['total_amount']);
        $this->assertSame(150000.0, $this->monthValue($credit['resultados']['monthly_fundings']['data']));
    }

    /**
     * Revisão do LF-1380 (F1) — os três filtros que nenhuma asserção via: o top
     * do Crédito (nomes e emails de pessoas), os contadores de processos do
     * Crédito e as reativações da Análise. Âncora positiva com a rede inteira
     * (o alheio ESTÁ lá), depois a estrutura (o alheio sai).
     */
    public function test_credito_e_reativacoes_seguem_o_ambito_nos_dois_valores(): void
    {
        // rede_inteira: estrutura + alheio.
        $credit = $this->props($this->od, 'dashboard.credit');
        $topIds = collect($credit['resultados']['top_users'])->pluck('id')->sort()->values()->all();
        $this->assertSame([$this->ownC->id, $this->foreignC->id], $topIds);
        $this->assertSame(2, $credit['resultados']['proposals']['deeded']);
        $this->assertSame(3, $credit['resultados']['proposals']['pending_validation']);

        $analyse = $this->props($this->od, 'dashboard.analyse');
        $this->assertSame(3.0, $this->monthValue($analyse['resultados']['dash']['recuperados']));
        $this->assertSame(3, array_sum($analyse['resultados']['weeks']['recuperados']));

        // propria_estrutura: só a estrutura.
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        $credit = $this->props($this->od, 'dashboard.credit');
        $top = collect($credit['resultados']['top_users']);
        $this->assertSame([$this->ownC->id], $top->pluck('id')->all());
        $this->assertSame(150000.0, (float) $top->first()['value']);
        $this->assertNotContains($this->foreignC->email, $top->pluck('email')->all());
        $this->assertSame(1, $credit['resultados']['proposals']['deeded']);
        $this->assertSame(1, $credit['resultados']['proposals']['pending_validation']);

        $analyse = $this->props($this->od, 'dashboard.analyse');
        $this->assertSame(1.0, $this->monthValue($analyse['resultados']['dash']['recuperados']));
        $this->assertSame(1, array_sum($analyse['resultados']['weeks']['recuperados']));
    }

    /**
     * Revisão do LF-1380 (F3) — as Cobranças do Diretor de Operações são as da
     * estrutura com os DOIS valores da definição: o mesmo âmbito das Apólices
     * em Risco, para onde os cartões levam.
     */
    public function test_as_cobrancas_ficam_na_estrutura_com_os_dois_valores(): void
    {
        foreach ([VisibilityScope::WHOLE_NETWORK, VisibilityScope::OWN_STRUCTURE] as $value) {
            $this->setOdScope($value);
            $charges = $this->props($this->od, 'dashboard.charges');
            $this->assertSame(1, $charges['resultados']['cards']['overdue']['policies'], $value);
            $this->assertSame(40.0, (float) $charges['resultados']['cards']['overdue']['amount'], $value);
        }

        // Âncora: o CEO continua a ler a empresa (os dois recibos).
        $ceo = $this->user('Chefe', 'CEO');
        $this->assertSame(2, $this->props($ceo, 'dashboard.charges')['resultados']['cards']['overdue']['policies']);
    }

    // ------------------------------------------------------------------
    // Organograma: reestruturar só dentro da estrutura (revisão F2)
    // ------------------------------------------------------------------

    public function test_com_propria_estrutura_so_reestrutura_dentro_da_estrutura(): void
    {
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        // Âncora positiva: mover o consultor da estrutura para baixo do DDJ da
        // estrutura passa.
        $this->actingAs($this->od)
            ->patch(route('organograma.update-supervisor', $this->ownC), ['supervisor_id' => $this->ownDdj->id])
            ->assertRedirect();
        $this->assertSame($this->ownDdj->id, $this->ownC->fresh()->supervisor_id);

        // Puxar um DE de fora para baixo de si: 403, nada muda.
        $this->actingAs($this->od)
            ->patch(route('organograma.update-supervisor', $this->foreignDe), ['supervisor_id' => $this->od->id])
            ->assertForbidden();
        $this->assertNull($this->foreignDe->fresh()->supervisor_id);

        // Pôr alguém da estrutura debaixo de um superior de fora: 403.
        $this->actingAs($this->od)
            ->patch(route('organograma.update-supervisor', $this->ownC), ['supervisor_id' => $this->foreignDe->id])
            ->assertForbidden();
        $this->assertSame($this->ownDdj->id, $this->ownC->fresh()->supervisor_id);
    }

    public function test_com_rede_inteira_reestrutura_a_rede_como_antes(): void
    {
        $this->actingAs($this->od)
            ->patch(route('organograma.update-supervisor', $this->foreignDe), ['supervisor_id' => $this->od->id])
            ->assertRedirect();
        $this->assertSame($this->od->id, $this->foreignDe->fresh()->supervisor_id);
    }

    /**
     * Revisão do LF-1380 (F4) — um ciclo em supervisor_id que passa pelo
     * Diretor de Operações (ele tem como superior alguém da própria estrutura)
     * não pode pendurar os separadores que leem a estrutura. As Cobranças ficam
     * de fora: vão por AtRiskPolicyService::scopeFor(), o mesmo caminho de main.
     */
    /** LF-1861 — a Mida dá ao Diretor de Operações os mesmos totais que o /painel/producao, nos dois âmbitos. */
    public function test_a_producao_de_empresa_da_mida_segue_o_ambito_do_diretor_de_operacoes(): void
    {
        $mida = function () {
            $r = app(\App\Services\Mida\MidaToolRegistry::class)->execute('get_production_summary',
                ['scope' => 'company', 'year' => now()->year, 'month' => now()->month], $this->od);
            $this->assertTrue($r['ok'], (string) $r['content']);

            return json_decode($r['content'], true);
        };

        $network = $mida();
        $this->assertEqualsWithDelta(6912.0, $network['insurance']['api'], 0.005);
        $this->assertEqualsWithDelta(1137654.0, $network['funding']['amount'], 0.005);

        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);
        $screen = $this->props($this->od, 'dashboard.production')['resultados']['production'];
        $own = $mida();
        $this->assertEqualsWithDelta($this->monthValue($screen['insurance']['yearly']), $own['insurance']['api'], 0.005);
        $this->assertEqualsWithDelta($this->monthValue($screen['funding']['yearly']), $own['funding']['amount'], 0.005);
        $this->assertEqualsWithDelta(1234.0, $own['insurance']['api'], 0.005);
        $this->assertStringContainsString('estrutura própria', $own['scope']);
    }

    public function test_um_ciclo_na_estrutura_nao_pendura_os_separadores(): void
    {
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);
        $this->od->forceFill(['supervisor_id' => $this->ownC->id])->save();

        $cs = $this->props($this->od, 'dashboard.cs');
        $this->assertSame([$this->ownC->id], $this->memberIds($cs));

        $production = $this->props($this->od, 'dashboard.production');
        $this->assertSame(1234.0, $this->monthValue($production['resultados']['production']['insurance']['yearly']));
        $this->assertStringContainsString('4 pessoas', $production['resultados']['scope']['who']);

        $leads = $this->props($this->od, 'dashboard.leads');
        $this->assertSame(1, $leads['resultados']['kpis']['total']);

        $this->assertSame(1, $this->props($this->od, 'dashboard.credit')['resultados']['fundings']['total']);
        $this->assertSame(1.0, $this->monthValue($this->props($this->od, 'dashboard.analyse')['resultados']['dash']['cancelados']));
    }

    public function test_a_definicao_do_diretor_de_operacoes_nao_mexe_nos_outros_papeis(): void
    {
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        $ceo = $this->user('Chefe', 'CEO');
        $production = $this->props($ceo, 'dashboard.production');
        $this->assertSame(6912.0, $this->monthValue($production['resultados']['production']['insurance']['yearly']));
        $this->assertNull($production['resultados']['scope']);

        $nc = $this->user('Coordenadora Nacional', 'NationalCoordinator');
        $cs = $this->props($nc, 'dashboard.cs');
        $this->assertContains($this->foreignC->id, $this->memberIds($cs));
        $this->assertTrue($cs['resultados']['team']['network']);
    }

    // ------------------------------------------------------------------
    // Parâmetros adulterados
    // ------------------------------------------------------------------

    public function test_um_team_member_alheio_cai_em_todos_com_propria_estrutura(): void
    {
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        // Âncora: o próprio consultor pode ser escolhido.
        $own = $this->props($this->od, 'dashboard.cs', ['team_member' => $this->ownC->id]);
        $this->assertSame($this->ownC->id, $own['resultados']['team']['selected']);

        $tampered = $this->props($this->od, 'dashboard.cs', ['team_member' => $this->foreignC->id]);
        $this->assertNull($tampered['resultados']['team']['selected']);
        $this->assertNotContains($this->foreignC->id, $this->memberIds($tampered));
        $this->assertSame(1, $tampered['resultados']['policies']['aprovadas']);
    }

    public function test_um_user_id_alheio_na_producao_cai_na_estrutura_com_propria_estrutura(): void
    {
        // Com a rede inteira o ?user_id do alheio é legítimo (âncora).
        $network = $this->props($this->od, 'dashboard.production', ['user_id' => $this->foreignC->id]);
        $this->assertSame($this->foreignC->id, $network['resultados']['selected_user_id']);
        $this->assertSame(5678.0, $this->monthValue($network['resultados']['production']['insurance']['yearly']));

        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);

        $own = $this->props($this->od, 'dashboard.production', ['user_id' => $this->ownC->id]);
        $this->assertSame($this->ownC->id, $own['resultados']['selected_user_id']);
        $this->assertSame(1234.0, $this->monthValue($own['resultados']['production']['insurance']['yearly']));

        $tampered = $this->props($this->od, 'dashboard.production', ['user_id' => $this->foreignC->id]);
        $this->assertNull($tampered['resultados']['selected_user_id']);
        $this->assertNull($tampered['resultados']['selected_user']);
        $this->assertSame(1234.0, $this->monthValue($tampered['resultados']['production']['insurance']['yearly']));
    }

    // ------------------------------------------------------------------
    // Separadores desenhados == rotas que deixam entrar
    // ------------------------------------------------------------------

    /** As rotas dos separadores que OperationsDirectorDashboard.jsx desenha. */
    private function drawnTabRoutes(): array
    {
        $jsx = file_get_contents(resource_path('js/Components/Dashboard/OperationsDirectorDashboard.jsx'));
        preg_match_all('/path: "([a-z.]+)"/', $jsx, $m);

        return $m[1];
    }

    public function test_os_separadores_desenhados_sao_exatamente_as_rotas_que_o_deixam_entrar(): void
    {
        $drawn = $this->drawnTabRoutes();
        $this->assertCount(9, $drawn);

        // Cada separador desenhado abre.
        foreach ($drawn as $route) {
            $this->actingAs($this->od)->get(route($route))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('role', 'OperationsDirector'));
        }

        // Cada rota do mapa que o deixa entrar é um separador desenhado.
        $allowed = array_keys(array_filter(
            DashboardAccess::ROUTE_ROLES,
            fn (array $roles) => in_array('OperationsDirector', $roles, true)
        ));
        $this->assertNotEmpty($allowed);
        foreach ($allowed as $route) {
            $this->assertContains($route, $drawn, "{$route} deixa entrar o Diretor de Operações mas não é desenhado");
        }

        // E o que não é desenhado não abre.
        foreach (['dashboard.contracts', 'dashboard.payments', 'dashboard.expenses', 'dashboard.total', 'dashboard.wallets'] as $route) {
            $this->actingAs($this->od)->get(route($route))->assertForbidden();
        }
        $this->actingAs($this->od)->get(route('dashboard.team'))->assertRedirect(route('dashboard'));
    }

    // ------------------------------------------------------------------
    // Definições Gerais e migração
    // ------------------------------------------------------------------

    public function test_definicoes_gerais_mostram_a_linha_e_gravam_o_valor(): void
    {
        $ceo = $this->user('Chefe', 'CEO');

        $this->actingAs($ceo)->get(route('admin.general-settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('visibilityScope.roles', fn ($roles) => collect($roles)->pluck('label', 'name')->get('OperationsDirector') === 'Diretor de Operações')
                ->where('visibilityScope.current.OperationsDirector', 'rede_inteira'));

        $this->actingAs($ceo)
            ->put(route('admin.general-settings.update'), [
                'cc_upload_mandatory' => true,
                'cc_upload_mandatory_funding' => false,
                'life_quote_itp60' => true,
                'life_quote_doencas_graves' => true,
                'life_quote_update_capital' => true,
                'mida_visible_roles' => ['CEO'],
                'visibility_scope' => ['OperationsDirector' => 'propria_estrutura'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::settingFor('OperationsDirector'));
        $this->assertSame([$this->ownC->id], $this->memberIds($this->props($this->od, 'dashboard.cs')));
    }

    public function test_a_migracao_acrescenta_o_papel_sem_reescrever_escolhas(): void
    {
        $migration = require database_path('migrations/2026_09_29_090000_add_operations_director_to_visibility_scope.php');

        // Uma instalação onde a linha existe sem o papel e o DE foi aberto.
        GeneralSetting::where('key', VisibilityScope::SETTING_KEY)->update(['value' => json_encode([
            'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura',
        ])]);
        $migration->up();
        $migration->up();
        $this->assertSame([
            'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura',
            'OperationsDirector' => 'rede_inteira',
        ], GeneralSetting::getValue(VisibilityScope::SETTING_KEY));

        // Uma escolha já feita para o papel nunca é reescrita.
        $this->setOdScope(VisibilityScope::OWN_STRUCTURE);
        $migration->up();
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::settingFor('OperationsDirector'));

        // down() tira só a chave nova.
        $migration->down();
        $stored = GeneralSetting::getValue(VisibilityScope::SETTING_KEY);
        $this->assertArrayNotHasKey('OperationsDirector', $stored);
        $this->assertSame('rede_inteira', $stored['TeamDirector']);
    }
}
