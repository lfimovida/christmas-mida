<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\BusinessSector;
use App\Models\GeneralSetting;
use App\Models\PolicyStatus;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Support\VisibilityScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100309 / LF-1398 — «âmbito de visibilidade por papel».
 *
 * Uma definição de backoffice (VisibilityScope) decide, para o DE, o DDJ, o
 * Consultor e o Formando (LF-100323), se
 * veem só a própria estrutura (por omissão) ou a rede inteira, e três ecrãs a
 * leem: o organograma, o separador Equipa do dashboard e a lista/ficha de
 * candidatos. Cada teste de restrição tem primeiro uma âncora positiva (o que
 * TEM de aparecer) e compara conjuntos exatos, e o mesmo utilizador é depois
 * visto com a definição a `rede_inteira`, para que uma classe que devolvesse
 * sempre o mesmo valor pusesse um dos dois lados a vermelho.
 *
 * Estrutura:
 *
 *   CEO
 *   ├── DDJ Norte
 *   │   ├── DE Alvo ─── Consultor Direto ─── Consultor Neto
 *   │   └── DE Irmão ── Consultor Irmão
 *   └── DDJ Sul ────── DE Sul ─── Consultor Sul
 *   Consultor Solto (sem supervisor)
 */
class VisibilityScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $ddj;
    private User $de;
    private User $direct;
    private User $grandchild;
    private User $siblingDe;
    private User $siblingConsultant;
    private User $ddjSouth;
    private User $deSouth;
    private User $consultantSouth;
    private User $loose;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO', 'SuperAdmin', 'AcademyDirector', 'NationalCoordinator',
            'JuniorDistrictDirector', 'TeamDirector', 'Consultant', 'Trainee', 'Inactive',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // O separador Equipa lê estes catálogos (mesmo fixture de TeamDashboardNumbersTest).
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled') ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
            [2, 'funding-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug, 'name' => $name, 'business_sector_id' => $sector,
                ])->save();
            }
        }

        $this->ceo = $this->person('CEO Teste', 'CEO');
        $this->ddj = $this->person('DDJ Norte', 'JuniorDistrictDirector', $this->ceo);
        $this->de = $this->person('DE Alvo', 'TeamDirector', $this->ddj);
        $this->direct = $this->person('Consultor Direto', 'Consultant', $this->de);
        $this->grandchild = $this->person('Consultor Neto', 'Consultant', $this->direct);
        $this->siblingDe = $this->person('DE Irmão', 'TeamDirector', $this->ddj);
        $this->siblingConsultant = $this->person('Consultor Irmão', 'Consultant', $this->siblingDe);
        $this->ddjSouth = $this->person('DDJ Sul', 'JuniorDistrictDirector', $this->ceo);
        $this->deSouth = $this->person('DE Sul', 'TeamDirector', $this->ddjSouth);
        $this->consultantSouth = $this->person('Consultor Sul', 'Consultant', $this->deSouth);
        $this->loose = $this->person('Consultor Solto', 'Consultant');
    }

    private function person(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email_verified_at' => now(),
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function setScope(string $role, string $value): void
    {
        $current = VisibilityScope::settings();
        $current[$role] = $value;
        GeneralSetting::updateOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            ['value' => json_encode($current), 'type' => 'json']
        );
    }

    /** Ids de uma árvore do organograma, a qualquer profundidade. */
    private function treeIds(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            $ids[] = $node['id'];
            $ids = array_merge($ids, $this->treeIds($node['children'] ?? []));
        }
        sort($ids);

        return $ids;
    }

    private function ids(User ...$users): array
    {
        $ids = array_map(fn (User $u) => $u->id, $users);
        sort($ids);

        return $ids;
    }

    private function orgChart(User $viewer): array
    {
        $props = [];
        $this->actingAs($viewer)->get(route('organograma.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function teamMemberIds(User $viewer): array
    {
        $members = [];
        $this->actingAs($viewer)->get(route('dashboard.team'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$members) {
                $members = $page->toArray()['props']['resultados']['team'];
            });

        $ids = array_map(fn ($m) => $m['id'], $members['members']);
        sort($ids);

        return ['ids' => $ids, 'team' => $members];
    }

    // ------------------------------------------------------------------
    // A definição
    // ------------------------------------------------------------------

    public function test_the_migration_seeds_de_and_ddj_restricted_by_default(): void
    {
        $this->assertSame(
            [
                'TeamDirector' => 'propria_estrutura', 'JuniorDistrictDirector' => 'propria_estrutura',
                'Consultant' => 'propria_estrutura', 'Trainee' => 'propria_estrutura',
                // LF-1380 — o Diretor de Operações entra com a rede inteira,
                // que é o que via antes de ser governado.
                'OperationsDirector' => 'rede_inteira',
            ],
            GeneralSetting::getValue(VisibilityScope::SETTING_KEY)
        );
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->de));
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->ddj));
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->loose));
        // Papéis que a definição não governa ficam como estavam.
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($this->ceo));
    }

    public function test_roles_are_a_union_a_broader_role_wins_a_narrower_one_does_not(): void
    {
        $deAndNc = $this->person('DE e CN', 'TeamDirector');
        $deAndNc->assignRole('NationalCoordinator');
        $deAndConsultant = $this->person('DE e Consultor', 'TeamDirector');
        $deAndConsultant->assignRole('Consultant');

        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($deAndConsultant));
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($deAndNc));
    }

    public function test_an_unknown_stored_value_falls_back_to_the_restricted_default(): void
    {
        GeneralSetting::where('key', VisibilityScope::SETTING_KEY)
            ->update(['value' => json_encode(['TeamDirector' => 'tudo', 'JuniorDistrictDirector' => 'rede_inteira'])]);

        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($this->ddj));
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->de));
    }

    // ------------------------------------------------------------------
    // Organograma
    // ------------------------------------------------------------------

    public function test_org_chart_de_sees_own_team_and_direct_superior_only(): void
    {
        $props = $this->orgChart($this->de);

        // Âncora: o superior no topo, o DE por baixo, e a subárvore inteira dele.
        $this->assertSame($this->ddj->id, $props['tree'][0]['id']);
        $this->assertSame($this->de->id, $props['tree'][0]['children'][0]['id']);
        $this->assertSame($this->ids($this->ddj, $this->de, $this->direct, $this->grandchild), $this->treeIds($props['tree']));
        // O resto da rede e a lista «sem supervisor» não vêm.
        $this->assertSame([], $props['unlinked']);
        $this->assertSame('propria_estrutura', $props['scope']);
    }

    public function test_org_chart_de_with_whole_network_sees_everyone(): void
    {
        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);

        $props = $this->orgChart($this->de);

        $this->assertSame($this->ids(
            $this->ceo, $this->ddj, $this->de, $this->direct, $this->grandchild,
            $this->siblingDe, $this->siblingConsultant, $this->ddjSouth, $this->deSouth, $this->consultantSouth
        ), $this->treeIds($props['tree']));
        $this->assertSame([$this->loose->id], array_column($props['unlinked'], 'id'));
        $this->assertSame('rede_inteira', $props['scope']);
    }

    public function test_org_chart_ddj_sees_own_district_and_the_ceo_and_not_the_other_district(): void
    {
        $props = $this->orgChart($this->ddj);

        $this->assertSame($this->ceo->id, $props['tree'][0]['id']);
        $this->assertSame($this->ids(
            $this->ceo, $this->ddj, $this->de, $this->direct, $this->grandchild, $this->siblingDe, $this->siblingConsultant
        ), $this->treeIds($props['tree']));

        $this->setScope('JuniorDistrictDirector', VisibilityScope::WHOLE_NETWORK);
        $this->assertContains($this->consultantSouth->id, $this->treeIds($this->orgChart($this->ddj)['tree']));
    }

    public function test_org_chart_of_the_ceo_is_never_affected(): void
    {
        $everyone = $this->ids(
            $this->ceo, $this->ddj, $this->de, $this->direct, $this->grandchild,
            $this->siblingDe, $this->siblingConsultant, $this->ddjSouth, $this->deSouth, $this->consultantSouth
        );

        $this->assertSame($everyone, $this->treeIds($this->orgChart($this->ceo)['tree']));

        foreach (array_keys(VisibilityScope::ROLES) as $role) {
            $this->setScope($role, VisibilityScope::WHOLE_NETWORK);
        }
        $this->assertSame($everyone, $this->treeIds($this->orgChart($this->ceo)['tree']));
    }

    public function test_org_chart_survives_a_supervisor_cycle_under_the_viewer(): void
    {
        // O neto passa a supervisionar o DE: DE → Direto → Neto → DE.
        $this->de->forceFill(['supervisor_id' => $this->grandchild->id])->save();

        $props = $this->orgChart($this->de);

        // Sem superior fora do ciclo: o DE é a raiz e cada pessoa aparece uma vez.
        $this->assertSame($this->de->id, $props['tree'][0]['id']);
        $this->assertSame($this->ids($this->de, $this->direct, $this->grandchild), $this->treeIds($props['tree']));
    }

    // ------------------------------------------------------------------
    // Organograma — Consultor e Formando (LF-100323)
    // ------------------------------------------------------------------

    public function test_org_chart_consultant_sees_its_direct_superior_and_itself_only(): void
    {
        // LF-100694 — o Consultor só lê com equipa.
        $team = $this->person('Formando da Equipa', 'Trainee', $this->siblingConsultant);
        $props = $this->orgChart($this->siblingConsultant);

        // Âncora: o DE dele no topo, ele por baixo e a equipa dele — nenhum par.
        $this->assertSame($this->siblingDe->id, $props['tree'][0]['id']);
        $this->assertSame($this->siblingConsultant->id, $props['tree'][0]['children'][0]['id']);
        $this->assertSame($this->ids($this->siblingDe, $this->siblingConsultant, $team), $this->treeIds($props['tree']));
        $this->assertSame([], $props['unlinked']);
        $this->assertSame('propria_estrutura', $props['scope']);
    }

    public function test_org_chart_consultant_with_whole_network_sees_everyone(): void
    {
        $this->setScope('Consultant', VisibilityScope::WHOLE_NETWORK);

        $props = $this->orgChart($this->siblingConsultant);

        $this->assertSame($this->ids(
            $this->ceo, $this->ddj, $this->de, $this->direct, $this->grandchild,
            $this->siblingDe, $this->siblingConsultant, $this->ddjSouth, $this->deSouth, $this->consultantSouth
        ), $this->treeIds($props['tree']));
        $this->assertSame([$this->loose->id], array_column($props['unlinked'], 'id'));
        $this->assertSame('rede_inteira', $props['scope']);
    }

    public function test_org_chart_consultant_without_supervisor_or_team_is_refused_and_with_a_team_sees_only_its_own(): void
    {
        // LF-100694 — sem equipa e sem superior a página só o mostrava a ele.
        $this->actingAs($this->loose)->get(route('organograma.index'))->assertNotFound();

        $team = $this->person('Formando do Solto', 'Trainee', $this->loose);
        $props = $this->orgChart($this->loose);

        $this->assertSame($this->ids($this->loose, $team), $this->treeIds($props['tree']));
        $this->assertSame([], $props['unlinked']);
    }

    public function test_org_chart_trainee_follows_its_own_setting(): void
    {
        $trainee = $this->person('Formando Sul', 'Trainee', $this->deSouth);

        // LF-100694 — o Formando sem equipa não entra por omissão.
        $this->actingAs($trainee)->get(route('organograma.index'))->assertNotFound();

        // O Consultor na rede inteira não abre nada ao Formando.
        $this->setScope('Consultant', VisibilityScope::WHOLE_NETWORK);
        $this->actingAs($trainee)->get(route('organograma.index'))->assertNotFound();

        $this->setScope('Trainee', VisibilityScope::WHOLE_NETWORK);
        $this->assertContains($this->ceo->id, $this->treeIds($this->orgChart($trainee)['tree']));
    }

    public function test_org_chart_restricted_keeps_an_active_user_whose_supervisor_is_inactive(): void
    {
        // O Consultor Direto sai: o Neto (ativo) fica com um supervisor inativo.
        $this->direct->syncRoles(['Inactive']);

        $props = $this->orgChart($this->de);

        // Âncora: o Neto continua na estrutura do DE, pendurado no DE.
        $this->assertSame($this->ids($this->ddj, $this->de, $this->grandchild), $this->treeIds($props['tree']));
        $deNode = $props['tree'][0]['children'][0];
        $this->assertSame($this->de->id, $deNode['id']);
        $this->assertSame([$this->grandchild->id], array_column($deNode['children'], 'id'));
    }

    public function test_org_chart_restricted_climbs_over_an_inactive_direct_superior(): void
    {
        // O DE Irmão sai: o superior ativo do Consultor Irmão passa a ser o DDJ Norte.
        $this->siblingDe->syncRoles(['Inactive']);
        $team = $this->person('Formando da Equipa', 'Trainee', $this->siblingConsultant);

        $props = $this->orgChart($this->siblingConsultant);

        $this->assertSame($this->ddj->id, $props['tree'][0]['id']);
        $this->assertSame($this->ids($this->ddj, $this->siblingConsultant, $team), $this->treeIds($props['tree']));
    }

    public function test_org_chart_restricted_survives_a_cycle_of_inactive_supervisors(): void
    {
        // Dois inativos que se supervisionam um ao outro por cima do Consultor Sul.
        $a = $this->person('Inativo A', 'Inactive');
        $b = $this->person('Inativo B', 'Inactive', $a);
        $a->forceFill(['supervisor_id' => $b->id])->save();
        $this->consultantSouth->forceFill(['supervisor_id' => $a->id])->save();
        $team = $this->person('Formando da Equipa', 'Trainee', $this->consultantSouth);

        $props = $this->orgChart($this->consultantSouth);

        $this->assertSame($this->ids($this->consultantSouth, $team), $this->treeIds($props['tree']));
    }

    public function test_a_consultant_setting_does_not_widen_a_screen_the_consultant_cannot_read(): void
    {
        $deAndConsultant = $this->person('DE e Consultor', 'TeamDirector');
        $deAndConsultant->assignRole('Consultant');
        $this->setScope('Consultant', VisibilityScope::WHOLE_NETWORK);

        // Âncora: pela regra geral (organograma) a união dá-lhe a rede.
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($deAndConsultant));
        // Nos candidatos só os recrutadores alargam: continua restrito.
        $this->assertTrue(VisibilityScope::restrictsToOwnStructure(
            $deAndConsultant, \App\Policies\AcademyCandidatePolicy::DIRECTOR_TIER
        ));
    }

    public function test_the_consultant_migration_adds_missing_roles_without_overwriting_choices(): void
    {
        // Uma instalação onde o #384 já correu e o negócio abriu a rede ao DE.
        GeneralSetting::where('key', VisibilityScope::SETTING_KEY)->update(['value' => json_encode([
            'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura', 'Trainee' => 'rede_inteira',
        ])]);

        $migration = require database_path('migrations/2026_09_24_120000_add_consultant_trainee_to_visibility_scope.php');
        $migration->up();
        $migration->up();

        $this->assertSame([
            'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura',
            'Trainee' => 'rede_inteira', 'Consultant' => 'propria_estrutura',
        ], GeneralSetting::getValue(VisibilityScope::SETTING_KEY));
    }

    public function test_general_settings_lists_consultant_and_trainee_and_saves_them(): void
    {
        $this->actingAs($this->ceo)->get(route('admin.general-settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('visibilityScope.roles', fn ($roles) => collect($roles)->pluck('label', 'name')->all() === [
                    'TeamDirector' => 'Diretor de Equipa',
                    'JuniorDistrictDirector' => 'Diretor Distrital Júnior',
                    'Consultant' => 'Consultor',
                    'Trainee' => 'Formando',
                    'OperationsDirector' => 'Diretor de Operações',
                ])
                ->where('visibilityScope.current.Consultant', 'propria_estrutura'));

        $this->actingAs($this->ceo)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'visibility_scope' => ['Consultant' => 'rede_inteira'],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($this->loose));
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->de));
    }

    // ------------------------------------------------------------------
    // Revisão do PR #394 — o payload inteiro, pares e definições
    // ------------------------------------------------------------------

    /**
     * Todas as strings do payload Inertia (props partilhadas incluídas), a
     * qualquer profundidade: um nome, email ou telefone de terceiros em
     * QUALQUER sítio do JSON conta, não só na árvore.
     */
    private function orgChartStrings(User $viewer): array
    {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        $json = $this->actingAs($viewer)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->get(route('organograma.index'))
            ->assertOk()
            ->json();

        $strings = [];
        array_walk_recursive($json, function ($v) use (&$strings) {
            if (is_string($v)) {
                $strings[] = $v;
            }
        });

        return $strings;
    }

    public function test_review_restricted_consultant_payload_carries_no_third_party_name_email_or_phone(): void
    {
        // Um par (mesmo DE) — sem ele um organograma que mostrasse os colegas
        // continuava com dois nós e nenhum teste o via.
        $peer = $this->person('Consultor Par', 'Consultant', $this->siblingDe);
        // LF-100694 — o Consultor só lê com equipa; a equipa dele é dele, não terceiros.
        $team = $this->person('Formando da Equipa', 'Trainee', $this->siblingConsultant);

        $everyone = User::all();
        foreach ($everyone as $u) {
            $u->forceFill(['phone_number' => '91'.str_pad((string) $u->id, 7, '0', STR_PAD_LEFT)])->save();
        }

        $props = $this->orgChart($this->siblingConsultant);
        $this->assertSame($this->ids($this->siblingDe, $this->siblingConsultant, $team), $this->treeIds($props['tree']));

        $strings = $this->orgChartStrings($this->siblingConsultant);

        // Âncora: o superior e o próprio estão no JSON pelo nome.
        $this->assertContains('DE Irmão', $strings);
        $this->assertContains('Consultor Irmão', $strings);

        foreach ($everyone as $u) {
            if (in_array($u->id, [$this->siblingDe->id, $this->siblingConsultant->id, $team->id], true)) {
                continue;
            }
            $u->refresh();
            $this->assertNotContains($u->name, $strings, "nome de terceiro no payload: {$u->name}");
            $this->assertNotContains($u->email, $strings, "email de terceiro no payload: {$u->name}");
            $this->assertNotContains($u->phone_number, $strings, "telefone de terceiro no payload: {$u->name}");
        }
        $this->assertNotContains($peer->name, $strings);
    }

    public function test_review_restricted_consultant_with_inactive_superior_sees_the_next_active_one_and_no_peers(): void
    {
        // O DE Irmão sai; o Consultor Par (ativo) fica, como o viewer, pendurado
        // no DDJ Norte — que também tem o DE Alvo por baixo. Nenhum dos dois
        // pode aparecer ao Consultor Irmão, nem o nome do inativo.
        $peer = $this->person('Consultor Par', 'Consultant', $this->siblingDe);
        $this->siblingDe->syncRoles(['Inactive']);
        $team = $this->person('Formando da Equipa', 'Trainee', $this->siblingConsultant);

        $props = $this->orgChart($this->siblingConsultant);

        // Âncora: o primeiro superior ativo no topo e o próprio por baixo.
        $this->assertSame($this->ddj->id, $props['tree'][0]['id']);
        $this->assertSame([$this->siblingConsultant->id], array_column($props['tree'][0]['children'], 'id'));
        $this->assertSame($this->ids($this->ddj, $this->siblingConsultant, $team), $this->treeIds($props['tree']));

        $strings = $this->orgChartStrings($this->siblingConsultant);
        $this->assertContains('DDJ Norte', $strings);
        $this->assertNotContains('Consultor Par', $strings);
        $this->assertNotContains('DE Alvo', $strings);
        $this->assertNotContains('DE Irmão', $strings);
        $this->assertNotContains($peer->email, $strings);
    }

    public function test_review_the_consultant_migration_on_an_install_without_the_384_row_and_down(): void
    {
        $path = database_path('migrations/2026_09_24_120000_add_consultant_trainee_to_visibility_scope.php');

        // Instalação onde a linha do #384 ainda não existe.
        GeneralSetting::where('key', VisibilityScope::SETTING_KEY)->delete();
        $migration = require $path;
        $migration->up();
        $migration->up();

        $this->assertSame(VisibilityScope::DEFAULTS, GeneralSetting::getValue(VisibilityScope::SETTING_KEY));

        // down() tira só as duas chaves novas e deixa a escolha do DE.
        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);
        $migration->down();
        // (LF-1380: a linha nasce dos DEFAULTS, que já trazem o Diretor de
        // Operações — o down() desta migração não é dono dessa chave.)
        $this->assertSame(
            ['TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura', 'OperationsDirector' => 'rede_inteira'],
            GeneralSetting::getValue(VisibilityScope::SETTING_KEY)
        );

        // E voltar a subir repõe-nas restritas sem mexer no DE.
        $migration->up();
        $this->assertSame(
            [
                'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura',
                'OperationsDirector' => 'rede_inteira',
                'Consultant' => 'propria_estrutura', 'Trainee' => 'propria_estrutura',
            ],
            GeneralSetting::getValue(VisibilityScope::SETTING_KEY)
        );
    }

    public function test_review_a_consultant_cannot_open_or_change_the_scope(): void
    {
        // Âncora: o CEO abre a página.
        $this->actingAs($this->ceo)->get(route('admin.general-settings.index'))->assertOk();

        $this->assertRefused($this->actingAs($this->siblingConsultant)->get(route('admin.general-settings.index')));
        $this->assertRefused($this->actingAs($this->siblingConsultant)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'visibility_scope' => ['Consultant' => 'rede_inteira', 'Trainee' => 'rede_inteira'],
            ])));

        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->siblingConsultant));
        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::settingFor('Trainee'));
    }

    public function test_review_a_role_outside_the_setting_still_sees_the_whole_network(): void
    {
        // Registo (decisão pendente do André): o Coordenador Nacional está
        // fora da definição e continua a ver a rede toda.
        $cn = $this->person('CN Teste', 'NationalCoordinator', $this->ceo);

        $props = $this->orgChart($cn);

        $this->assertSame('rede_inteira', $props['scope']);
        $this->assertContains($this->consultantSouth->id, $this->treeIds($props['tree']));
        $this->assertContains($this->siblingConsultant->id, $this->treeIds($props['tree']));
    }

    // ------------------------------------------------------------------
    // Dashboard — separador Equipa
    // ------------------------------------------------------------------

    public function test_dashboard_team_of_a_de_is_its_own_team_by_default_and_the_network_when_widened(): void
    {
        $own = $this->teamMemberIds($this->de);
        $this->assertSame([$this->direct->id], $own['ids']);
        $this->assertFalse($own['team']['network']);

        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);

        $network = $this->teamMemberIds($this->de);
        $this->assertSame($this->ids(
            $this->direct, $this->grandchild, $this->siblingConsultant, $this->consultantSouth, $this->loose
        ), $network['ids']);
        $this->assertTrue($network['team']['network']);
        $this->assertSame('Consultant', $network['team']['network_role']);
        // As listas do «Mais >>» continuam limitadas à estrutura: o separador di-lo.
        $this->assertTrue($network['team']['drilldown_limited']);
    }

    public function test_dashboard_team_of_a_ddj_follows_the_setting_too(): void
    {
        $this->assertSame($this->ids($this->de, $this->siblingDe), $this->teamMemberIds($this->ddj)['ids']);

        $this->setScope('JuniorDistrictDirector', VisibilityScope::WHOLE_NETWORK);

        $this->assertSame(
            $this->ids($this->de, $this->siblingDe, $this->deSouth),
            $this->teamMemberIds($this->ddj)['ids']
        );
    }

    public function test_dashboard_team_of_the_ceo_is_never_affected(): void
    {
        $before = $this->teamMemberIds($this->ceo);
        $this->assertSame($this->ids($this->ddj, $this->ddjSouth), $before['ids']);

        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);
        $this->setScope('JuniorDistrictDirector', VisibilityScope::WHOLE_NETWORK);

        $this->assertSame($before['ids'], $this->teamMemberIds($this->ceo)['ids']);
    }

    // ------------------------------------------------------------------
    // Recrutamento — lista e ficha de candidatos
    // ------------------------------------------------------------------

    private function candidate(string $name, ?User $owner, ?User $referrer = null): AcademyCandidate
    {
        static $n = 0;
        $n++;

        return AcademyCandidate::create([
            'nome_completo' => $name,
            'email' => "candidato.lf100309.{$n}@gmail.com",
            'contacto' => '+35191234567' . ($n % 10),
            'status' => 'pending',
            'recruitment_stage' => 'novo',
            'owner_id' => $owner?->id,
            'referrer_id' => $referrer?->id ?? $owner?->id,
        ]);
    }

    private function listedCandidateIds(User $viewer): array
    {
        $ids = [];
        $this->actingAs($viewer)->get(route('academy.candidates.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$ids) {
                $ids = array_column($page->toArray()['props']['candidates']['data'], 'id');
            });
        sort($ids);

        return $ids;
    }

    /** @return array<string, AcademyCandidate> */
    private function candidates(): array
    {
        return [
            'own' => $this->candidate('Do DE', $this->de),
            'team' => $this->candidate('Do consultor do DE', $this->direct),
            'legacy' => $this->candidate('Legado referido pelo DE', null, $this->de),
            'sibling' => $this->candidate('Do DE irmão', $this->siblingDe),
            'south' => $this->candidate('Do DE Sul', $this->deSouth),
        ];
    }

    private function candidateIds(AcademyCandidate ...$candidates): array
    {
        $ids = array_map(fn ($c) => $c->id, $candidates);
        sort($ids);

        return $ids;
    }

    public function test_candidates_de_sees_only_its_own_and_gets_403_on_the_others(): void
    {
        $c = $this->candidates();

        // Âncora: os seus três aparecem (o próprio, o da equipa e o legado por referrer).
        $this->assertSame($this->candidateIds($c['own'], $c['team'], $c['legacy']), $this->listedCandidateIds($this->de));

        $this->actingAs($this->de)->get(route('academy.candidates.show', $c['own']->id))->assertOk();
        $this->actingAs($this->de)->get(route('academy.candidates.show', $c['sibling']->id))->assertForbidden();
        $this->actingAs($this->de)->get(route('academy.candidates.show', $c['south']->id))->assertForbidden();
    }

    public function test_candidates_de_with_whole_network_reads_every_candidate(): void
    {
        $c = $this->candidates();
        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);

        $this->assertSame($this->candidateIds(...array_values($c)), $this->listedCandidateIds($this->de));
        $this->actingAs($this->de)->get(route('academy.candidates.show', $c['sibling']->id))->assertOk();
        // Ler não é escrever: a escrita fora da estrutura continua recusada.
        $this->actingAs($this->de)
            ->post(route('academy.candidates.add-note', $c['sibling']->id), ['note' => 'x'])
            ->assertForbidden();
    }

    public function test_candidates_ddj_sees_its_district_and_not_the_other_one(): void
    {
        $c = $this->candidates();

        $this->assertSame(
            $this->candidateIds($c['own'], $c['team'], $c['legacy'], $c['sibling']),
            $this->listedCandidateIds($this->ddj)
        );
        $this->actingAs($this->ddj)->get(route('academy.candidates.show', $c['sibling']->id))->assertOk();
        $this->actingAs($this->ddj)->get(route('academy.candidates.show', $c['south']->id))->assertForbidden();

        $this->setScope('JuniorDistrictDirector', VisibilityScope::WHOLE_NETWORK);

        $this->assertSame($this->candidateIds(...array_values($c)), $this->listedCandidateIds($this->ddj));
        $this->actingAs($this->ddj)->get(route('academy.candidates.show', $c['south']->id))->assertOk();
    }

    public function test_candidates_ceo_and_roles_outside_the_setting_are_never_affected(): void
    {
        $c = $this->candidates();
        $all = $this->candidateIds(...array_values($c));
        $nc = $this->person('Coordenador Nacional', 'NationalCoordinator');

        $this->assertSame($all, $this->listedCandidateIds($this->ceo));
        $this->assertSame($all, $this->listedCandidateIds($nc));
        $this->actingAs($nc)->get(route('academy.candidates.show', $c['south']->id))->assertOk();
    }

    /**
     * Revisão do PR #384 — a união de papéis só alarga com um papel que, SOZINHO,
     * já lê candidatos. Formador (Trainer) e Gestora de Crédito não leem
     * nenhum: um DE que também o seja não pode passar a ler as fichas (NIF, CC,
     * morada) de toda a rede por isso.
     */
    public function test_candidates_a_role_without_candidate_access_does_not_widen_a_de(): void
    {
        $c = $this->candidates();

        foreach (['Trainer', 'CreditTeamManager'] as $extra) {
            Role::findOrCreate($extra, 'web');
            $this->de->syncRoles(['TeamDirector', $extra]);
            $this->de->refresh();

            // Âncora: os seus três continuam lá.
            $this->assertSame(
                $this->candidateIds($c['own'], $c['team'], $c['legacy']),
                $this->listedCandidateIds($this->de),
                "DE + {$extra}"
            );
            $this->actingAs($this->de)->get(route('academy.candidates.show', $c['own']->id))->assertOk();
            $this->actingAs($this->de)->get(route('academy.candidates.show', $c['south']->id))->assertForbidden();
        }

        // E um papel que lê candidatos sozinho (Diretor de Operações) alarga.
        Role::findOrCreate('OperationsDirector', 'web');
        $this->de->syncRoles(['TeamDirector', 'OperationsDirector']);
        $this->de->refresh();
        $this->assertSame($this->candidateIds(...array_values($c)), $this->listedCandidateIds($this->de));
    }

    /**
     * Revisão do PR #384 — por omissão o separador Equipa é o de antes, também
     * para um DE com um segundo papel: a rede só chega quando a DEFINIÇÃO do
     * papel do separador diz `rede_inteira`, não por a união de papéis dizer
     * «vê a rede» noutros ecrãs.
     */
    public function test_dashboard_team_of_a_de_with_a_second_role_is_unchanged_by_default(): void
    {
        Role::findOrCreate('Trainer', 'web');
        $this->de->assignRole('Trainer');
        $this->de->refresh();
        $this->assertSame('TeamDirector', $this->de->getRoleNames()->first());

        $own = $this->teamMemberIds($this->de);
        $this->assertSame([$this->direct->id], $own['ids']);
        $this->assertFalse($own['team']['network']);

        $this->setScope('TeamDirector', VisibilityScope::WHOLE_NETWORK);
        $this->assertTrue($this->teamMemberIds($this->de)['team']['network']);
    }

    // ------------------------------------------------------------------
    // Definições Gerais — quem muda o valor
    // ------------------------------------------------------------------

    private function settingsPayload(array $overrides = []): array
    {
        return array_merge([
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO'],
        ], $overrides);
    }

    public function test_ceo_changes_the_scope_in_general_settings(): void
    {
        $this->actingAs($this->ceo)->get(route('admin.general-settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('visibilityScope.current.TeamDirector', 'propria_estrutura')
                ->where('visibilityScope.current.JuniorDistrictDirector', 'propria_estrutura'));

        $this->actingAs($this->ceo)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'visibility_scope' => ['TeamDirector' => 'rede_inteira', 'NationalCoordinator' => 'rede_inteira'],
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // O DE mudou, os ausentes do pedido mantiveram-se, o cargo não governado não entrou.
        $this->assertSame(
            [
                'TeamDirector' => 'rede_inteira', 'JuniorDistrictDirector' => 'propria_estrutura',
                'Consultant' => 'propria_estrutura', 'Trainee' => 'propria_estrutura',
                'OperationsDirector' => 'rede_inteira',
            ],
            GeneralSetting::getValue(VisibilityScope::SETTING_KEY)
        );
        $this->assertSame(VisibilityScope::WHOLE_NETWORK, VisibilityScope::for($this->de));
    }

    public function test_an_invalid_value_is_rejected_and_nothing_changes(): void
    {
        $this->actingAs($this->ceo)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'visibility_scope' => ['TeamDirector' => 'tudo'],
            ]))
            ->assertSessionHasErrors('visibility_scope.TeamDirector');

        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->de));
    }

    public function test_a_de_cannot_change_the_scope(): void
    {
        // Âncora: a mesma submissão feita pelo CEO passa (ver teste acima); aqui o DE.
        $this->assertRefused($this->actingAs($this->de)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'visibility_scope' => ['TeamDirector' => 'rede_inteira'],
            ])));

        $this->assertRefused($this->actingAs($this->de)->get(route('admin.general-settings.index')));

        $this->assertSame(VisibilityScope::OWN_STRUCTURE, VisibilityScope::for($this->de));
    }

    /**
     * Recusa, seja qual for a forma (LF-100159): as Definições Gerais têm
     * `role:CEO|SuperAdmin` na rota, e o RoleMiddleware manda um pedido web
     * recusado para a homepage com o aviso; o 403 do controlador fica para
     * quem chegue sem a rota (JSON recebe 403 do próprio middleware).
     */
    private function assertRefused(\Illuminate\Testing\TestResponse $response): void
    {
        if ($response->status() === 403) {
            $this->assertTrue(true);

            return;
        }

        $this->assertTrue(
            $response->isRedirect(route('homepage')),
            'Esperava uma recusa (403 ou redirecionamento para a homepage), recebi ' . $response->status() . '.'
        );
        $response->assertSessionHas('error');
    }
}
