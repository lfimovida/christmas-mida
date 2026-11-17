<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\ConsultantContract;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100291 — «Contratos - Por cargo», «Contratos - Mediadores» e o terceiro
 * bloco (chave «pdeads», no ecrã «Emissões na Real Vida») serviam os MESMOS
 * três números. Agora:
 *  - Por cargo  = por cargo da biblioteca (Consultor, DE, DDJ), finalizados de total;
 *  - Mediadores = contratos dos consultores por estado (sem linha = pendente);
 *  - Emissões   = apólices, como antes, sob a chave «emissoes».
 *
 * Os fixtures são escolhidos para cada bloco dar números diferentes, e cada
 * um traz o vizinho que NÃO pode contar: consultor arquivado com contrato
 * finalizado, e uma linha de contrato de alguém sem cargo da biblioteca (CEO).
 */
class ContractsDashboardLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'AdministrativeCoordinator', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Inactive', 'FinancialDirector'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
        foreach ([['insurance-approved', 'Aprovada'], ['insurance-pending-validation', 'Pendente'], ['insurance-refused', 'Recusada']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();
            }
        }

        $this->ceo = $this->person('CEO Teste', 'CEO');
    }

    private function person(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function contract(User $user, string $status): void
    {
        ConsultantContract::create(['user_id' => $user->id, 'status' => $status]);
    }

    private function policy(User $owner, ?string $start = null, ?string $cancel = null): void
    {
        static $n = 0;
        Policy::create([
            'number' => '07/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => $start ?? now()->toDateString(),
            'cancel_date' => $cancel,
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $cancel
                ? PolicyStatus::firstWhere('slug', 'cancelled')->id
                : $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    /** Biblioteca: 4 consultores ativos, 2 DE, 1 DDJ; 4 apólices ativas. */
    private function seedLibrary(): void
    {
        $c1 = $this->person('Consultora Finalizada', 'Consultant');
        $this->contract($c1, ConsultantContract::STATUS_FINALIZADO);
        $c2 = $this->person('Consultor Rejeitado', 'Consultant');
        $this->contract($c2, ConsultantContract::STATUS_REJEITADO);
        $this->person('Consultora Sem Linha', 'Consultant');
        $c4 = $this->person('Consultor Pendente', 'Consultant');
        $this->contract($c4, ConsultantContract::STATUS_PENDENTE);

        // Vizinhos que não contam.
        $archived = $this->person('Consultor Arquivado', 'Consultant');
        $archived->assignRole('Inactive');
        $this->contract($archived, ConsultantContract::STATUS_FINALIZADO);
        $this->contract($this->ceo, ConsultantContract::STATUS_FINALIZADO);

        $d1 = $this->person('Diretora Finalizada', 'TeamDirector');
        $this->contract($d1, ConsultantContract::STATUS_FINALIZADO);
        $this->person('Diretor Sem Linha', 'TeamDirector');
        $this->person('DDJ Sem Linha', 'JuniorDistrictDirector');

        foreach ([$c1, $c1, $c2, $d1] as $owner) {
            $this->policy($owner);
        }
    }

    public function test_the_three_blocks_are_computed_separately(): void
    {
        $this->seedLibrary();

        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'contracts')
            ->where('resultados.porcargo', [
                ['role' => 'Consultant', 'label' => 'Consultores', 'finalizados' => 1, 'total' => 4, 'value' => '1 de 4'],
                ['role' => 'TeamDirector', 'label' => 'Diretores de Equipa', 'finalizados' => 1, 'total' => 2, 'value' => '1 de 2'],
                ['role' => 'JuniorDistrictDirector', 'label' => 'Diretores Distritais Júnior', 'finalizados' => 0, 'total' => 1, 'value' => '0 de 1'],
            ])
            ->where('resultados.mediadores', [
                ['status' => 'finalizado', 'label' => 'Contratos Finalizados', 'value' => '1'],
                ['status' => 'pendente', 'label' => 'Contratos Pendentes', 'value' => '2'],
                ['status' => 'rejeitado', 'label' => 'Contratos Rejeitados', 'value' => '1'],
            ])
            ->where('resultados.emissoes.0.value', '4')
            ->missing('resultados.pdeads')
        );
    }

    /**
     * O critério do card: nenhum par de blocos serve o mesmo conjunto de
     * números sob rótulos diferentes. Âmbito positivo primeiro (cada bloco tem
     * três cartões com valores), só depois a desigualdade.
     */
    public function test_no_two_blocks_serve_the_same_numbers(): void
    {
        $this->seedLibrary();

        $props = $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
            ->viewData('page')['props']['resultados'];

        $values = [];
        foreach (['porcargo', 'mediadores', 'emissoes'] as $block) {
            $this->assertCount(3, $props[$block], "{$block} tem de ter três cartões");
            $values[$block] = array_map(fn ($card) => (string) $card['value'], $props[$block]);
        }

        $this->assertNotEquals($values['porcargo'], $values['mediadores']);
        $this->assertNotEquals($values['mediadores'], $values['emissoes']);
        $this->assertNotEquals($values['porcargo'], $values['emissoes']);
    }

    /**
     * O selector de mês de «Emissões» filtra no servidor: apólice ativa pela
     * data de início, cancelada pela data de cancelamento. As apólices dos
     * outros dois blocos (arquivo) não têm selector.
     */
    public function test_the_emissoes_month_selector_filters_by_the_policy_dates(): void
    {
        $this->seedLibrary(); // 4 apólices ativas com início hoje
        $owner = User::role('Consultant')->first();
        $other = now()->startOfMonth()->subMonths(2);
        $this->policy($owner, $other->toDateString());
        $this->policy($owner, $other->toDateString(), now()->toDateString());

        // Sem mês: os totais de sempre.
        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.emissoes.0.value', '5')
            ->where('resultados.emissoes.2.value', '01')
        );

        // Este mês: as 4 que começaram hoje e o cancelamento de hoje.
        $this->actingAs($this->ceo)
            ->get(route('dashboard.contracts', ['emissoes_month' => now()->month, 'emissoes_year' => now()->year]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.emissoes.0.value', '4')
                ->where('resultados.emissoes.2.value', '01')
            );

        // Dois meses antes: só a ativa desse mês; o cancelamento não é desse mês.
        $this->actingAs($this->ceo)
            ->get(route('dashboard.contracts', ['emissoes_month' => $other->month, 'emissoes_year' => $other->year]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.emissoes.0.value', '1')
                ->where('resultados.emissoes.2.value', '00')
                // O arquivo não depende do mês.
                ->where('resultados.mediadores.0.value', '1')
            );
    }

    /** O cartão e a lista que ele abre contam o mesmo. */
    public function test_each_card_matches_the_library_page_it_opens(): void
    {
        $this->seedLibrary();

        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['cargo' => 'Consultant', 'estado' => 'pendente']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('ConsultantContracts/Index')
                ->where('counts.total', 4)
                ->where('counts.pendente', 2)
                ->where('counts.finalizado', 1)
                ->where('counts.rejeitado', 1)
                ->has('consultants', 2)
                ->where('consultants.0.name', 'Consultor Pendente')
                ->where('consultants.1.name', 'Consultora Sem Linha')
                ->where('filters.cargo', 'Consultant')
            );

        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['cargo' => 'TeamDirector']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.total', 2)
                ->where('counts.finalizado', 1)
                ->where('consultants.0.name', 'Diretor Sem Linha')
                ->where('consultants.0.role_label', 'Diretores de Equipa')
                ->where('consultants.1.name', 'Diretora Finalizada')
            );

        // Sem filtro de cargo: as 7 pessoas dos três cargos, nem o arquivado nem o CEO.
        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.total', 7)
                ->where('counts.finalizado', 2)
            );
    }

    public function test_a_team_director_contract_can_be_uploaded_to_the_private_disk(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $director = $this->person('Diretora Por Carregar', 'TeamDirector');

        $this->actingAs($this->ceo)
            ->post(route('consultant-contracts.store', $director->id), [
                'file' => UploadedFile::fake()->create('contrato-digitalizado.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect(route('consultant-contracts.show', $director->id));

        $contract = ConsultantContract::firstWhere('user_id', $director->id);
        $this->assertSame(ConsultantContract::STATUS_FINALIZADO, $contract->status);
        $this->assertSame('contrato-digitalizado.pdf', $contract->original_name);
        Storage::disk('private')->assertExists($contract->file_path);
        // Revisão #416: o ficheiro existe no privado (âncora acima); o público fica vazio.
        $this->assertSame([], Storage::disk('public')->allFiles());

        // Quem não tem cargo da biblioteca continua fora (404).
        $financial = $this->person('Diretora Financeira', 'FinancialDirector');
        $this->actingAs($this->ceo)->get(route('consultant-contracts.show', $financial->id))->assertNotFound();
    }

    public function test_library_stays_closed_to_other_roles(): void
    {
        // O middleware role: desta app devolve o utilizador para trás (302), não 403.
        $consultant = $this->person('Consultor Curioso', 'Consultant');

        $this->actingAs($consultant)->get(route('consultant-contracts.index'))->assertRedirect();
    }

    /**
     * Revisão #416 — todos os cartões, não só um: para cada cartão de «Por
     * cargo» e de «Mediadores», a página aberta com os filtros que o cartão
     * envia (Contracts.jsx: {cargo} e {cargo: Consultant, estado}) lista
     * exatamente o número que o cartão mostra.
     */
    public function test_every_card_matches_the_list_it_opens(): void
    {
        $this->seedLibrary();

        $blocks = $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
            ->viewData('page')['props']['resultados'];

        $this->assertCount(3, $blocks['porcargo']);
        foreach ($blocks['porcargo'] as $card) {
            $page = $this->actingAs($this->ceo)
                ->get(route('consultant-contracts.index', ['cargo' => $card['role']]))
                ->viewData('page')['props'];
            $this->assertSame($card['total'], count($page['consultants']), "total de {$card['role']}");
            $this->assertSame($card['finalizados'], $page['counts']['finalizado'], "finalizados de {$card['role']}");
        }

        $this->assertCount(3, $blocks['mediadores']);
        foreach ($blocks['mediadores'] as $card) {
            $page = $this->actingAs($this->ceo)
                ->get(route('consultant-contracts.index', ['cargo' => 'Consultant', 'estado' => $card['status']]))
                ->viewData('page')['props'];
            $this->assertSame((int) $card['value'], count($page['consultants']), "mediadores {$card['status']}");
        }
    }

    /**
     * Revisão #416 — um cargo da biblioteca que não exista na tabela roles
     * (base de dados antiga, cargo renomeado) não pode deitar abaixo o
     * dashboard nem a página: o cargo aparece a zero.
     */
    public function test_a_holder_role_missing_from_the_roles_table_does_not_break_the_screen(): void
    {
        $this->person('Consultora Finalizada', 'Consultant');
        Role::where('name', 'JuniorDistrictDirector')->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.porcargo.0.value', '0 de 1')
                ->where('resultados.porcargo.2.role', 'JuniorDistrictDirector')
                ->where('resultados.porcargo.2.value', '0 de 0')
            );

        $this->actingAs($this->ceo)->get(route('consultant-contracts.index', ['cargo' => 'JuniorDistrictDirector']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.cargo', 'JuniorDistrictDirector')
                ->where('counts.total', 0)
            );
    }

    /**
     * Revisão #416 — alargar a biblioteca a DE e DDJ não os torna leitores
     * nem editores: as acções continuam só para CEO, Coordenadora
     * Administrativa e (LF-1653) Diretora Financeira. Âmbito positivo primeiro (a Coordenadora entra e
     * carrega), depois o DE e o DDJ recusados em cada acção.
     */
    public function test_holder_roles_are_in_the_library_but_cannot_use_it(): void
    {
        Storage::fake('private');
        $director = $this->person('Diretor Curioso', 'TeamDirector');
        $ddj = $this->person('DDJ Curiosa', 'JuniorDistrictDirector');
        $coordinator = $this->person('Coordenadora Admin', 'AdministrativeCoordinator');

        $this->actingAs($coordinator)->get(route('consultant-contracts.index'))->assertOk();
        $this->actingAs($coordinator)
            ->post(route('consultant-contracts.store', $director->id), [
                'file' => UploadedFile::fake()->create('contrato.pdf', 50, 'application/pdf'),
            ])
            ->assertRedirect(route('consultant-contracts.show', $director->id));
        $path = ConsultantContract::firstWhere('user_id', $director->id)->file_path;
        Storage::disk('private')->assertExists($path);

        foreach ([$director, $ddj] as $holder) {
            $this->actingAs($holder)->get(route('consultant-contracts.index'))->assertRedirect();
            $this->actingAs($holder)->get(route('consultant-contracts.show', $director->id))->assertRedirect();
            $this->actingAs($holder)->get(route('consultant-contracts.view', $director->id))->assertRedirect();
            $this->actingAs($holder)
                ->post(route('consultant-contracts.store', $holder->id), [
                    'file' => UploadedFile::fake()->create('meu.pdf', 50, 'application/pdf'),
                ])
                ->assertRedirect();
            $this->actingAs($holder)
                ->patch(route('consultant-contracts.status', $director->id), ['status' => ConsultantContract::STATUS_REJEITADO])
                ->assertRedirect();
            $this->actingAs($holder)->delete(route('consultant-contracts.destroy', $director->id))->assertRedirect();
        }

        $this->assertSame(ConsultantContract::STATUS_FINALIZADO, ConsultantContract::firstWhere('user_id', $director->id)->status);
        Storage::disk('private')->assertExists($path);
        $this->assertFalse(ConsultantContract::where('user_id', $ddj->id)->exists());
    }

    /**
     * Revisão #416 — fronteira do mês no fuso da app (Europe/Lisbon em dev e
     * prod). created_at é gravado em hora de Lisboa e o filtro compara nessa
     * mesma hora: 30/09 23:30 é setembro e 01/10 00:30 é outubro. Um filtro
     * com limites convertidos para UTC poria as duas em outubro.
     */
    public function test_the_emissoes_month_boundary_follows_lisbon_time(): void
    {
        $tz = date_default_timezone_get();
        $appTz = config('app.timezone');
        try {
            date_default_timezone_set('Europe/Lisbon');
            config(['app.timezone' => 'Europe/Lisbon']);
            $pending = ProposalStatus::where('slug', 'insurance-pending-validation')->value('id');
            // Uma na última meia hora de setembro e outra na primeira de
            // outubro, ambas em hora de Lisboa: cada mês tem exatamente uma.
            foreach (['2026-09-30 23:30:00', '2026-10-01 00:30:00'] as $at) {
                \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse($at, 'Europe/Lisbon'));
                Proposal::factory()->insurance()->create(['proposal_status_id' => $pending, 'creator_id' => $this->ceo->id]);
            }
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-10-15 12:00:00', 'Europe/Lisbon'));

            $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
                ->assertInertia(fn (Assert $page) => $page->where('resultados.emissoes.1.value', '02'));

            foreach ([9, 10] as $month) {
                $this->actingAs($this->ceo)
                    ->get(route('dashboard.contracts', ['emissoes_month' => $month, 'emissoes_year' => 2026]))
                    ->assertInertia(fn (Assert $page) => $page->where('resultados.emissoes.1.value', '01'));
            }
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
            date_default_timezone_set($tz);
            config(['app.timezone' => $appTz]);
        }
    }

    /**
     * Revisão #416 — uma apólice cancelada sem data de cancelamento conta nos
     * totais (sem mês) e em nenhum mês. Dev tem 0 casos a 27/09 (70
     * canceladas, todas com data); o teste fixa a regra para quando houver.
     */
    public function test_a_cancelled_policy_without_date_counts_in_totals_only(): void
    {
        $owner = $this->person('Consultora Com Cancelada', 'Consultant');
        $this->policy($owner, now()->toDateString(), now()->toDateString());
        Policy::latest('id')->first()->update(['cancel_date' => null]);

        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
            ->assertInertia(fn (Assert $page) => $page->where('resultados.emissoes.2.value', '01'));

        $this->actingAs($this->ceo)
            ->get(route('dashboard.contracts', ['emissoes_month' => now()->month, 'emissoes_year' => now()->year]))
            ->assertInertia(fn (Assert $page) => $page->where('resultados.emissoes.2.value', '00'));
    }

    /**
     * Revisão #416 — um mês sem dados dá zeros em «Emissões» e não mexe no
     * arquivo; um mês inválido é «sem filtro» (totais de sempre).
     */
    public function test_a_month_without_data_zeroes_emissoes_only_and_bad_months_mean_no_filter(): void
    {
        $this->seedLibrary();

        $all = $this->actingAs($this->ceo)->get(route('dashboard.contracts'))->viewData('page')['props']['resultados'];
        $this->assertSame('4', $all['emissoes'][0]['value']);

        $empty = $this->actingAs($this->ceo)
            ->get(route('dashboard.contracts', ['emissoes_month' => 1, 'emissoes_year' => 2001]))
            ->viewData('page')['props']['resultados'];
        $this->assertSame(['0', '00', '00'], array_column($empty['emissoes'], 'value'));
        $this->assertSame($all['porcargo'], $empty['porcargo']);
        $this->assertSame($all['mediadores'], $empty['mediadores']);

        foreach ([13, 0, 'abc'] as $bad) {
            $this->actingAs($this->ceo)
                ->get(route('dashboard.contracts', ['emissoes_month' => $bad]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('resultados.emissoes.0.value', '4'));
        }
    }

    /**
     * LF-1653 (André, 08/11/2026) — a Diretora Financeira usa a Consulta de
     * Contratos como o CEO e a Coordenadora Administrativa: lista, ficha,
     * carregar, mudar o estado, abrir o ficheiro e remover. Só com o cargo
     * dela (no DEV é o único cargo da Liliana).
     */
    public function test_financial_director_uses_the_library_like_the_ceo(): void
    {
        Storage::fake('private');
        $financial = $this->person('Diretora Financeira', 'FinancialDirector');
        $this->assertSame(['FinancialDirector'], $financial->getRoleNames()->all());
        $consultant = $this->person('Consultora Por Carregar', 'Consultant');

        $this->actingAs($financial)->get(route('consultant-contracts.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ConsultantContracts/Index')
                ->where('consultants.0.name', 'Consultora Por Carregar')
            );
        $this->actingAs($financial)->get(route('consultant-contracts.show', $consultant->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('ConsultantContracts/Show'));

        $this->actingAs($financial)
            ->post(route('consultant-contracts.store', $consultant->id), [
                'file' => UploadedFile::fake()->create('contrato.pdf', 50, 'application/pdf'),
            ])
            ->assertRedirect(route('consultant-contracts.show', $consultant->id));
        $contract = ConsultantContract::firstWhere('user_id', $consultant->id);
        $this->assertSame(ConsultantContract::STATUS_FINALIZADO, $contract->status);
        $this->assertSame($financial->id, $contract->uploaded_by);
        Storage::disk('private')->assertExists($contract->file_path);

        $this->actingAs($financial)->get(route('consultant-contracts.view', $consultant->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($financial)
            ->patch(route('consultant-contracts.status', $consultant->id), ['status' => ConsultantContract::STATUS_REJEITADO])
            ->assertRedirect(route('consultant-contracts.show', $consultant->id));
        $this->assertSame(ConsultantContract::STATUS_REJEITADO, $contract->fresh()->status);

        $path = $contract->file_path;
        $this->actingAs($financial)->delete(route('consultant-contracts.destroy', $consultant->id))
            ->assertRedirect(route('consultant-contracts.show', $consultant->id));
        $this->assertNull($contract->fresh()->file_path);
        Storage::disk('private')->assertMissing($path);
    }

    /**
     * LF-1653 — abrir à Financeira não abre a mais ninguém: o Consultor e o
     * Gestor de Equipa de Crédito continuam recusados em cada ação (o `role:`
     * desta app responde com 302 para trás, não 403), e nada muda na base.
     */
    public function test_library_stays_closed_to_roles_outside_the_list(): void
    {
        Storage::fake('private');
        Role::findOrCreate('CreditTeamManager', 'web');
        $consultant = $this->person('Consultora Com Contrato', 'Consultant');
        $this->actingAs($this->ceo)
            ->post(route('consultant-contracts.store', $consultant->id), [
                'file' => UploadedFile::fake()->create('contrato.pdf', 50, 'application/pdf'),
            ])
            ->assertRedirect();
        $path = ConsultantContract::firstWhere('user_id', $consultant->id)->file_path;

        foreach (['Consultant', 'CreditTeamManager'] as $role) {
            $outsider = $this->person("Fora {$role}", $role);

            $this->actingAs($outsider)->get(route('consultant-contracts.index'))->assertRedirect();
            $this->actingAs($outsider)->get(route('consultant-contracts.show', $consultant->id))->assertRedirect();
            $this->actingAs($outsider)->get(route('consultant-contracts.view', $consultant->id))->assertRedirect();
            $this->actingAs($outsider)
                ->post(route('consultant-contracts.store', $consultant->id), [
                    'file' => UploadedFile::fake()->create('outro.pdf', 50, 'application/pdf'),
                ])
                ->assertRedirect();
            $this->actingAs($outsider)
                ->patch(route('consultant-contracts.status', $consultant->id), ['status' => ConsultantContract::STATUS_REJEITADO])
                ->assertRedirect();
            $this->actingAs($outsider)->delete(route('consultant-contracts.destroy', $consultant->id))->assertRedirect();

            $this->assertFalse(\App\Support\RouteRoleGate::allows($outsider, 'consultant-contracts.index'), $role);
        }

        $contract = ConsultantContract::firstWhere('user_id', $consultant->id);
        $this->assertSame(ConsultantContract::STATUS_FINALIZADO, $contract->status);
        $this->assertSame($path, $contract->file_path);
        Storage::disk('private')->assertExists($path);
    }
}
