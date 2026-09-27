<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\PerformanceAnalysis;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use App\Support\ProductionStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100342 — a produção de equipa soma TODA a estrutura, incluindo quem a
 * administra, e ninguém entra duas vezes.
 *
 * A estrutura do Diretor de Equipa usada em todos os testes (valores em
 * potências de 2, para que qualquer subconjunto contado se leia no total):
 *
 *   DE (o próprio)                                     1
 *   ├── C1          supervisor_id = DE                 2
 *   │   └── Admin   supervisor_id = C1, Coord. Adm.   16   (papel administrativo, 2 níveis abaixo)
 *   ├── C2          SÓ Supervision ativa → DE          4   (supervisor_id nulo: o caso que ficava de fora)
 *   └── C3          supervisor_id = C1 E Supervision ativa → DE
 *                                                      8   (os dois caminhos da LF-100118: conta UMA vez)
 *
 *   Fora da estrutura:
 *     Ex           Supervision → DE já terminada, sem supervisor_id      64
 *     Mudou        supervisor_id = DE, mas Supervision ativa → Outro    128
 *     Alheio       ninguém                                              256
 *
 * Total esperado para o DE: 1 + 2 + 4 + 8 + 16 = 31.
 */
class TeamProductionStructureTest extends TestCase
{
    use RefreshDatabase;

    private User $de;
    private User $c1;
    private User $c2;
    private User $c3;
    private User $admin;
    private User $ex;
    private User $moved;
    private User $other;
    private User $stranger;

    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'AdministrativeCoordinator'] as $role) {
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

        $this->de = $this->person('Diretora da Estrutura', 'TeamDirector');
        $this->other = $this->person('Outro Diretor', 'TeamDirector');
        $this->c1 = $this->person('Consultora Um', 'Consultant', $this->de);
        $this->admin = $this->person('Administrativa da Estrutura', 'AdministrativeCoordinator', $this->c1);
        $this->c2 = $this->person('Consultor Dois', 'Consultant');
        $this->c3 = $this->person('Consultor Tres', 'Consultant', $this->c1);
        $this->ex = $this->person('Consultor que Saiu', 'Consultant');
        $this->moved = $this->person('Consultor que Mudou', 'Consultant', $this->de);
        $this->stranger = $this->person('Consultor Alheio', 'Consultant');

        $this->supervise($this->c2, $this->de, now()->subMonths(2));
        $this->supervise($this->c3, $this->de, now()->subMonth());
        $this->supervise($this->ex, $this->de, now()->subYear(), now()->subMonths(3));
        $this->supervise($this->moved, $this->other, now()->subWeek());
    }

    private function person(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function supervise(User $user, User $supervisor, $start, $end = null): void
    {
        Supervision::create([
            'user_id' => $user->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end?->toDateString(),
        ]);
    }

    private function policy(User $owner, float $api): void
    {
        static $n = 0;

        Policy::create([
            'number' => '42/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->startOfMonth()->addDays(2)->toDateString(),
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function seedPolicies(): void
    {
        foreach ([
            [$this->de, 1], [$this->c1, 2], [$this->c2, 4], [$this->c3, 8], [$this->admin, 16],
            [$this->ex, 64], [$this->moved, 128], [$this->stranger, 256],
        ] as [$owner, $api]) {
            $this->policy($owner, $api);
        }
    }

    private function sorted(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    private function expectedIds(): array
    {
        return $this->sorted([$this->de->id, $this->c1->id, $this->c2->id, $this->c3->id, $this->admin->id]);
    }

    // -------------------------------------------------------------------
    // A função única
    // -------------------------------------------------------------------

    public function test_the_structure_is_the_person_plus_everyone_below_by_effective_parent(): void
    {
        $structure = ProductionStructure::at();

        // Âncora positiva: os cinco, e nenhum dos três de fora.
        $this->assertSame($this->expectedIds(), $this->sorted($structure->memberIds($this->de->id)));

        // Os diretos pelo pai efetivo: C2 (só Supervision) e C3 (Supervision
        // manda sobre supervisor_id) entram; o «Mudou» já é de outro diretor.
        $this->assertSame(
            $this->sorted([$this->c1->id, $this->c2->id, $this->c3->id]),
            $this->sorted($structure->directReportIds($this->de->id))
        );
        $this->assertSame([$this->admin->id], $structure->directReportIds($this->c1->id));
        $this->assertSame([$this->moved->id], $structure->directReportIds($this->other->id));

        // Os ramos não se sobrepõem: C3 está no ramo dele, não no de C1.
        $branches = $structure->branches([$this->c1->id, $this->c3->id]);
        $this->assertSame($this->sorted([$this->c1->id, $this->admin->id]), $this->sorted($branches[$this->c1->id]));
        $this->assertSame([$this->c3->id], $branches[$this->c3->id]);
    }

    public function test_a_supervisor_id_cycle_terminates_and_counts_each_person_once(): void
    {
        // C1 → Admin → C1: um ciclo abaixo do DE não pode pendurar o pedido
        // nem pôr ninguém duas vezes na lista.
        $this->c1->forceFill(['supervisor_id' => $this->admin->id])->save();

        $ids = ProductionStructure::at()->memberIds($this->admin->id);

        $this->assertSame($this->sorted([$this->admin->id, $this->c1->id]), $this->sorted($ids));
        $this->assertCount(count(array_unique($ids)), $ids);
    }

    // -------------------------------------------------------------------
    // Dashboard — separador Equipa
    // -------------------------------------------------------------------

    public function test_equipa_sums_the_whole_structure_including_the_director_and_the_admin_once(): void
    {
        $this->seedPolicies();

        $this->actingAs($this->de)->get(route('dashboard.team'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'team')
                ->where('resultados.team.scope_ids', fn ($ids) => $this->sorted(collect($ids)->all()) === $this->expectedIds())
                // O carrossel: o próprio primeiro, depois os três diretos.
                ->where('resultados.team.members', function ($members) {
                    $members = collect($members)->values();

                    return $members->pluck('id')->all() === [
                            $this->de->id,
                            // por nome: Consultor Dois, Consultor Tres, Consultora Um
                            $this->c2->id, $this->c3->id, $this->c1->id,
                        ]
                        && $members[0]['is_viewer'] === true
                        && $members[0]['team_size'] === 0
                        && $members->slice(1)->every(fn ($m) => $m['is_viewer'] === false);
                })
                ->where('resultados.policies.aprovadas', 5)
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), fn ($v) => abs((float) $v - 31.0) < 0.005)
                // A lista de produção: uma linha por cartão, cada uma com o
                // seu ramo — C1 leva a administrativa (2+16), C3 fica só com
                // os 8 dele (não entra também no ramo de C1).
                ->where('resultados.teamProduction.seguros', function ($rows) {
                    $byName = collect($rows)->pluck('value', 'name')->map(fn ($v) => round((float) $v, 2))->all();

                    return $byName === [
                        'Consultora Um' => 18.0,
                        'Consultor Tres' => 8.0,
                        'Consultor Dois' => 4.0,
                        'Diretora da Estrutura' => 1.0,
                    ];
                })
            );
    }

    public function test_picking_the_director_in_the_carousel_shows_only_their_own_production(): void
    {
        $this->seedPolicies();

        $this->actingAs($this->de)->get(route('dashboard.team', ['team_member' => $this->de->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.selected', $this->de->id)
                ->where('resultados.team.scope_ids', [$this->de->id])
                ->where('resultados.policies.aprovadas', 1)
            );

        // E escolher C1 traz o ramo dele, com a administrativa.
        $this->actingAs($this->de)->get(route('dashboard.team', ['team_member' => $this->c1->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.scope_ids', fn ($ids) => $this->sorted(collect($ids)->all()) === $this->sorted([$this->c1->id, $this->admin->id]))
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), fn ($v) => abs((float) $v - 18.0) < 0.005)
            );
    }

    // -------------------------------------------------------------------
    // Análise de Performance — «Produção de Equipa»
    // -------------------------------------------------------------------

    public function test_performance_analysis_team_production_is_the_same_structure(): void
    {
        foreach ([
            [$this->de, 1], [$this->c1, 2], [$this->c2, 4], [$this->c3, 8], [$this->admin, 16],
            [$this->ex, 64], [$this->moved, 128], [$this->stranger, 256],
        ] as [$owner, $api]) {
            PerformanceAnalysis::create([
                'user_id' => $owner->id,
                'year' => now()->year,
                'month' => now()->month,
                'api' => $api,
                'credits' => $api * 1000,
                'rgpds' => 0,
                'recruitment' => 0,
                'personal' => true,
            ]);
        }

        $this->actingAs($this->de)
            ->get(route('performance.analysis.team', ['year' => now()->year, 'month' => now()->month]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // Toda a estrutura abaixo, incluindo quem só está ligado pela
                // Supervision e a administrativa.
                ->where('teamMembers', fn ($members) => $this->sorted(collect($members)->pluck('id')->all())
                    === $this->sorted([$this->c1->id, $this->c2->id, $this->c3->id, $this->admin->id]))
                // C1: pessoal 2, equipa 2 + 16 (C3 é da DE, não de C1).
                ->where('teamMembers', function ($members) {
                    $c1 = collect($members)->firstWhere('id', $this->c1->id);

                    return abs((float) $c1['individual_api'] - 2.0) < 0.005
                        && abs((float) $c1['api_goal'] - 18.0) < 0.005;
                })
                // Top de Diretores de Equipa: a DE com a estrutura inteira,
                // 31 — nem 30 (sem ela), nem 32 (ela contada duas vezes),
                // nem 39 (C3 duas vezes).
                ->where('globalTopPerformers', function ($top) {
                    $de = collect($top)->firstWhere('id', $this->de->id);

                    return $de !== null && abs((float) $de['api'] - 31.0) < 0.005;
                })
            );
    }
}
