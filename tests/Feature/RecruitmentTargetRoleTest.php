<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\User;
use App\Policies\AcademyCandidatePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1398 — recrutamento para toda a hierarquia, mas SÓ para baixo.
 *
 * O cartão «Recrutamento» abre a lista de candidatos (+ adicionar) a DE, DDJ,
 * Coordenadores e CEO; cada papel só cria candidatos dos cargos abaixo do seu
 * nível (`cargo_pretendido`); a conversão candidato → formando continua
 * reservada à Academia / CEO.
 */
class RecruitmentTargetRoleTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = [
        'CEO', 'SuperAdmin', 'AcademyDirector', 'OperationsDirector', 'AdministrativeCoordinator',
        'NationalCoordinator', 'Coordinator', 'JuniorDistrictDirector', 'TeamDirector',
        'Consultant', 'FinancialDirector', 'Trainee',
    ];

    private const DDJ = 'Diretor Distrito Júnior';
    private const DE = 'Diretor de Equipa';
    private const CONSULTOR = 'Consultor';

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web');
            $user = User::factory()->create([
                'email_verified_at' => now(),
                'can_access_insurance' => true,
            ]);
            $user->assignRole($role);
            $this->users[$role] = $user;
        }
    }

    private function user(string $role): User
    {
        return $this->users[$role];
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'nome_completo' => 'Candidata Teste',
            'email' => 'candidata.lf1398@gmail.com',
            'contacto' => '+351912345678',
        ], $overrides);
    }

    private function makeCandidate(array $attributes = []): AcademyCandidate
    {
        return AcademyCandidate::create(array_merge([
            'nome_completo' => 'Candidato Existente',
            'email' => 'candidato.existente.lf1398@gmail.com',
            'contacto' => '+351912345679',
            'status' => 'pending',
            'recruitment_stage' => 'novo',
        ], $attributes));
    }

    // ---- Matriz da policy ---------------------------------------------------

    public function test_allowed_target_roles_per_role(): void
    {
        $policy = app(AcademyCandidatePolicy::class);
        $all = [self::DDJ, self::DE, self::CONSULTOR];

        $expected = [
            'CEO' => $all,
            'SuperAdmin' => $all,
            'AcademyDirector' => $all,
            'OperationsDirector' => $all,
            'AdministrativeCoordinator' => $all,
            'NationalCoordinator' => $all,
            'Coordinator' => $all,
            'JuniorDistrictDirector' => [self::DE, self::CONSULTOR],
            'TeamDirector' => [self::CONSULTOR],
            'Consultant' => [],
            'FinancialDirector' => [],
            'Trainee' => [],
        ];

        foreach ($expected as $role => $roles) {
            $this->assertSame($roles, $policy->allowedTargetRoles($this->user($role)), "allowedTargetRoles({$role})");
        }
    }

    public function test_policy_matrix_create_versus_final_conversion(): void
    {
        $candidate = $this->makeCandidate();

        $recruiters = [
            'CEO', 'SuperAdmin', 'AcademyDirector', 'OperationsDirector', 'AdministrativeCoordinator',
            'NationalCoordinator', 'Coordinator', 'JuniorDistrictDirector', 'TeamDirector',
        ];
        $managers = ['CEO', 'SuperAdmin', 'AcademyDirector'];

        foreach (self::ROLES as $role) {
            $gate = Gate::forUser($this->user($role));

            $this->assertSame(
                in_array($role, $recruiters, true),
                $gate->allows('create', AcademyCandidate::class),
                "{$role}: create"
            );

            // Conversão em formando, recusa e eliminação: só Academia / CEO.
            foreach (['register', 'reject', 'delete'] as $ability) {
                $this->assertSame(
                    in_array($role, $managers, true),
                    $gate->allows($ability, $candidate),
                    "{$role}: {$ability}"
                );
            }
        }
    }

    // ---- Controller: 422 fora do nível --------------------------------------

    public function test_team_director_gets_422_when_recruiting_above_consultant(): void
    {
        foreach ([self::DE, self::DDJ] as $cargo) {
            $this->actingAs($this->user('TeamDirector'))
                ->postJson(route('academy.candidates.store'), $this->payload(['cargo_pretendido' => $cargo]))
                ->assertStatus(422)
                ->assertJsonPath('errors.cargo_pretendido.0', 'Ao seu nível só pode recrutar para: Consultor.');
        }

        $this->assertDatabaseMissing('academy_candidates', ['email' => 'candidata.lf1398@gmail.com']);

        // …e para Consultor cria normalmente.
        $this->actingAs($this->user('TeamDirector'))
            ->post(route('academy.candidates.store'), $this->payload(['cargo_pretendido' => self::CONSULTOR]))
            ->assertRedirect();

        $this->assertDatabaseHas('academy_candidates', [
            'email' => 'candidata.lf1398@gmail.com',
            'cargo_pretendido' => self::CONSULTOR,
            'owner_id' => $this->user('TeamDirector')->id,
        ]);
    }

    public function test_ddj_recruits_team_directors_but_not_ddjs(): void
    {
        $this->actingAs($this->user('JuniorDistrictDirector'))
            ->postJson(route('academy.candidates.store'), $this->payload(['cargo_pretendido' => self::DDJ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.cargo_pretendido.0', 'Ao seu nível só pode recrutar para: Diretor de Equipa, Consultor.');

        $this->actingAs($this->user('JuniorDistrictDirector'))
            ->post(route('academy.candidates.store'), $this->payload(['cargo_pretendido' => self::DE]))
            ->assertRedirect();

        $this->assertDatabaseHas('academy_candidates', [
            'email' => 'candidata.lf1398@gmail.com',
            'cargo_pretendido' => self::DE,
        ]);
    }

    public function test_national_coordinator_and_ceo_recruit_every_target_role(): void
    {
        foreach (['NationalCoordinator' => 'nc', 'CEO' => 'ceo'] as $role => $tag) {
            $this->actingAs($this->user($role))
                ->post(route('academy.candidates.store'), $this->payload([
                    'email' => "candidata.{$tag}.lf1398@gmail.com",
                    'cargo_pretendido' => self::DDJ,
                ]))
                ->assertRedirect();

            $this->assertDatabaseHas('academy_candidates', [
                'email' => "candidata.{$tag}.lf1398@gmail.com",
                'cargo_pretendido' => self::DDJ,
            ]);
        }
    }

    public function test_unknown_target_role_is_still_rejected_for_managers(): void
    {
        $this->actingAs($this->user('CEO'))
            ->postJson(route('academy.candidates.store'), $this->payload(['cargo_pretendido' => 'Coordenador Nacional']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cargo_pretendido']);
    }

    public function test_update_keeps_an_out_of_level_target_role_but_blocks_changing_to_one(): void
    {
        // A Academia entregou ao DE um candidato a DDJ: o DE edita-o (morada,
        // contacto…) sem ter de mexer no cargo…
        $candidate = $this->makeCandidate([
            'owner_id' => $this->user('TeamDirector')->id,
            'cargo_pretendido' => self::DDJ,
        ]);

        $this->actingAs($this->user('TeamDirector'))
            ->patch(route('academy.candidates.update', $candidate->id), $this->payload([
                'email' => $candidate->email,
                'nome_completo' => 'Candidato Editado',
                'cargo_pretendido' => self::DDJ,
            ]))
            ->assertRedirect();

        $this->assertSame('Candidato Editado', $candidate->fresh()->nome_completo);
        $this->assertSame(self::DDJ, $candidate->fresh()->cargo_pretendido);

        // …mas não o pode passar para outro cargo acima do seu nível.
        $this->actingAs($this->user('TeamDirector'))
            ->patchJson(route('academy.candidates.update', $candidate->id), $this->payload([
                'email' => $candidate->email,
                'cargo_pretendido' => self::DE,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cargo_pretendido']);

        $this->assertSame(self::DDJ, $candidate->fresh()->cargo_pretendido);
    }

    // ---- Páginas: só os cargos permitidos chegam ao formulário -----------------

    public function test_create_page_exposes_only_the_allowed_target_roles(): void
    {
        $this->actingAs($this->user('TeamDirector'))
            ->get(route('academy.candidates.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Academy/Candidates/Create')
                ->where('allowedTargetRoles', [self::CONSULTOR])
                ->where('isAdmin', false));

        $this->actingAs($this->user('JuniorDistrictDirector'))
            ->get(route('academy.candidates.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('allowedTargetRoles', [self::DE, self::CONSULTOR]));

        $this->actingAs($this->user('CEO'))
            ->get(route('academy.candidates.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('allowedTargetRoles', [self::DDJ, self::DE, self::CONSULTOR])
                ->where('isAdmin', true));
    }

    public function test_show_page_includes_the_stored_target_role_for_the_editor(): void
    {
        $candidate = $this->makeCandidate([
            'owner_id' => $this->user('TeamDirector')->id,
            'cargo_pretendido' => self::DDJ,
        ]);

        $this->actingAs($this->user('TeamDirector'))
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Academy/Candidates/Show')
                ->where('allowedTargetRoles', [self::CONSULTOR, self::DDJ])
                ->where('isReadOnly', false));
    }

    // ---- Cartão «Recrutamento»: a página abre para toda a hierarquia -----------

    public function test_candidates_list_opens_for_every_recruiting_role_and_not_for_a_consultant(): void
    {
        foreach ([
            'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
            'CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'AcademyDirector',
        ] as $role) {
            $this->actingAs($this->user($role))
                ->get(route('academy.candidates.index'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Academy/Candidates/Index')
                    // «Criar Candidato» visível: todos os que entram podem adicionar.
                    ->where('isReadOnly', false));
        }

        foreach (['Consultant', 'FinancialDirector', 'Trainee'] as $role) {
            $response = $this->actingAs($this->user($role))->get(route('academy.candidates.index'));
            $this->assertContains($response->status(), [302, 403], "{$role} não devia entrar em Recrutamento");
        }
    }
}
