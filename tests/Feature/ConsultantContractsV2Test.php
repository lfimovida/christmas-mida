<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\ConsultantContract;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1701 (Plataforma 2.0, D9, página 1) — «Contratos dos consultores» 2.0.
 *
 * Com NETWORK_V2_ENABLED a mesma rota desenha ConsultantContracts/IndexV2 com
 * os 4 indicadores (por cargo, sobre a biblioteca inteira) e a «Produção este
 * mês»; desligada, o render é o de hoje, com os mesmos props. Quem abre a
 * página não muda com a flag.
 *
 * Fixtures: cada indicador tem o vizinho que NÃO pode contar (apólice anulada,
 * apólice do mês passado, consultor arquivado com produção, finalizado com
 * produção).
 */
class ConsultantContractsV2Test extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private InsuranceType $type;
    private PolicyStatus $active;
    private PolicyStatus $cancelled;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-15 12:00:00');

        foreach (['CEO', 'AdministrativeCoordinator', 'FinancialDirector', 'NationalCoordinator', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Inactive'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste-1701', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $this->cancelled = PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        $this->ceo = $this->person('CEO Teste', 'CEO');
    }

    private function person(string $name, string $role, ?string $code = null): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true, 'agent_code' => $code]);
        $user->assignRole($role);

        return $user;
    }

    private function contract(User $user, string $status): void
    {
        ConsultantContract::create(['user_id' => $user->id, 'status' => $status]);
    }

    private function policy(User $owner, string $start, float $api = 100, bool $cancelled = false): void
    {
        static $n = 0;
        Policy::create([
            'number' => '17/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => $start,
            'cancel_date' => $cancelled ? $start : null,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 20,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $cancelled ? $this->cancelled->id : $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function deed(User $owner, string $date): void
    {
        static $n = 0;
        Funding::create([
            'number' => 'LFS.17.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => $date,
            'deed_amount' => 150000,
            'user_id' => $owner->id,
        ]);
    }

    /** @return array<string, User> */
    private function seedNetwork(): array
    {
        $p = [];
        // Finalizada com produção: tem produção mas NÃO está por tratar.
        $p['fin'] = $this->person('Ana Finalizada', 'Consultant', '1380');
        $this->contract($p['fin'], ConsultantContract::STATUS_FINALIZADO);
        $this->policy($p['fin'], '2026-11-03', 1000);

        // Rejeitado com duas apólices este mês (uma no último dia): por tratar.
        $p['rej'] = $this->person('Bruno Rejeitado', 'Consultant', '1381');
        $this->contract($p['rej'], ConsultantContract::STATUS_REJEITADO);
        $this->policy($p['rej'], '2026-11-01', 200);
        $this->policy($p['rej'], '2026-11-30', 300);

        // Sem linha (pendente) com uma escritura este mês: por tratar.
        $p['deed'] = $this->person('Carla Escritura', 'TeamDirector', '1213');
        $this->deed($p['deed'], '2026-11-10');

        // Vizinhos que NÃO contam como produção deste mês.
        $p['old'] = $this->person('Duarte Mes Passado', 'Consultant');
        $this->policy($p['old'], '2026-10-31', 500);
        $this->deed($p['old'], '2026-12-01');
        $p['cancel'] = $this->person('Eva Anulada', 'JuniorDistrictDirector');
        $this->policy($p['cancel'], '2026-11-05', 500, cancelled: true);

        // Arquivado com produção e sem contrato: fora da biblioteca.
        $p['arch'] = $this->person('Filipe Arquivado', 'Consultant');
        $p['arch']->assignRole('Inactive');
        $this->policy($p['arch'], '2026-11-05', 500);

        return $p;
    }

    public function test_flag_off_renders_todays_page_with_todays_props(): void
    {
        config(['features.network_v2' => false]);
        $this->seedNetwork();

        $this->actingAs($this->ceo)->get(route('consultant-contracts.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ConsultantContracts/Index')
                ->has('consultants', 5)
                ->has('counts')
                ->has('filters', 3)
                ->has('statuses')
                ->has('roles')
                ->missing('tiles')
                ->has('consultants.0', 7)
                ->missing('consultants.0.production_api'));
    }

    public function test_flag_on_tiles_and_production_this_month(): void
    {
        config(['features.network_v2' => true]);
        $p = $this->seedNetwork();

        $response = $this->actingAs($this->ceo)->get(route('consultant-contracts.index'))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('ConsultantContracts/IndexV2')
            ->where('tiles.roles', [
                ['role' => 'Consultant', 'label' => 'Consultores', 'finalizados' => 1, 'total' => 3],
                ['role' => 'TeamDirector', 'label' => 'Diretores de Equipa', 'finalizados' => 0, 'total' => 1],
                ['role' => 'JuniorDistrictDirector', 'label' => 'Diretores Distritais Júnior', 'finalizados' => 0, 'total' => 1],
            ])
            ->where('tiles.production_no_contract', 2)
            ->where('tiles.rejeitados', 1)
            ->where('tiles.library_total', 5)
            ->has('consultants', 5));

        $rows = collect($response->viewData('page')['props']['consultants'])->keyBy('id');
        $this->assertSame(1020.0, (float) $rows[$p['fin']->id]['production_api']);
        $this->assertSame(1, $rows[$p['fin']->id]['production_policies']);
        $this->assertSame(540.0, (float) $rows[$p['rej']->id]['production_api']);
        $this->assertSame(2, $rows[$p['rej']->id]['production_policies'], 'o último dia do mês conta');
        $this->assertSame(1, $rows[$p['deed']->id]['production_deeds']);
        $this->assertSame(0, $rows[$p['old']->id]['production_policies'], 'mês passado não conta');
        $this->assertSame(0, $rows[$p['old']->id]['production_deeds'], 'mês seguinte não conta');
        $this->assertSame(0, $rows[$p['cancel']->id]['production_policies'], 'anulada não conta');
        $this->assertFalse($rows->has($p['arch']->id), 'arquivado fora da biblioteca');
        $this->assertSame('1213', $rows[$p['deed']->id]['agent_code']);
        $this->assertArrayNotHasKey('email', $rows[$p['fin']->id], 'a lista 2.0 não manda emails');
    }

    public function test_tiles_ignore_the_list_filters_and_focus_filters_the_list(): void
    {
        config(['features.network_v2' => true]);
        $p = $this->seedNetwork();

        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['nome' => 'Bruno', 'cargo' => 'Consultant', 'estado' => 'rejeitado']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('consultants', 1)
                ->where('consultants.0.id', $p['rej']->id)
                ->where('tiles.library_total', 5)
                ->where('tiles.production_no_contract', 2));

        $response = $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['foco' => 'producao-sem-contrato']))
            ->assertInertia(fn (Assert $page) => $page->where('filters.foco', 'producao-sem-contrato')->has('consultants', 2));
        $ids = collect($response->viewData('page')['props']['consultants'])->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$p['rej']->id, $p['deed']->id])->sort()->values()->all(), $ids);

        // Um foco desconhecido é «sem foco».
        $this->actingAs($this->ceo)->get(route('consultant-contracts.index', ['foco' => 'x']))
            ->assertInertia(fn (Assert $page) => $page->where('filters.foco', null)->has('consultants', 5));
    }

    public function test_who_opens_the_page_does_not_change_with_the_flag(): void
    {
        $roles = [
            'CEO' => 200, 'AdministrativeCoordinator' => 200, 'FinancialDirector' => 200,
            // RoleMiddleware recusa com um redirect para a página inicial (302), não com 403.
            'NationalCoordinator' => 302, 'TeamDirector' => 302, 'Consultant' => 302,
        ];
        $people = [];
        foreach ($roles as $role => $_) {
            $people[$role] = $role === 'CEO' ? $this->ceo : $this->person("Pessoa {$role}", $role);
        }

        foreach ([false, true] as $flag) {
            config(['features.network_v2' => $flag]);
            foreach ($roles as $role => $status) {
                $response = $this->actingAs($people[$role])->get(route('consultant-contracts.index'))
                    ->assertStatus($status);
                if ($status === 302) {
                    $response->assertRedirect(route('homepage'));
                }
            }
        }
    }
}
