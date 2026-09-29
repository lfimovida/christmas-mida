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
        // Produção (financiamentos) e Crédito: escrituras deste mês.
        $this->deed($this->ownC, 150000);
        $this->deed($this->foreignC, 987654);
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

    private function deed(User $owner, float $amount): Funding
    {
        static $n = 0;

        return Funding::create([
            'number' => 'LFS.13.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => now()->toDateString(),
            'deed_amount' => $amount,
            'user_id' => $owner->id,
            'proposal_id' => null,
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

        $charges = $this->props($this->od, 'dashboard.charges');
        $this->assertSame(2, $charges['resultados']['cards']['overdue']['policies']);
        $this->assertSame(540.0, (float) $charges['resultados']['cards']['overdue']['amount']);
        $this->assertSame('de toda a carteira da L&F', $charges['resultados']['scope_label']);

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
