<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quem entra em `/processos` — a matriz (L3 da revisão da LF-100244).
 *
 * A LF-100244 extraiu a lista de papéis do `checkAccess()` para uma
 * `public const ACCESS_ROLES`, porque o módulo de Imobiliário precisa de fazer
 * a mesma pergunta antes de desenhar um link para lá. A extracção preserva o
 * comportamento — mas passou a haver uma **lista de controlo de acesso editável
 * a partir de outro módulo**, e a suite inteira não tinha um único teste que
 * exercitasse a entrada em `/processos`.
 *
 * Foi medido: retirar `'FinancialDirector'` da constante deixava tudo verde.
 *
 * A rede são **dois** testes, e é preciso dizer o que cada um apanha, porque um
 * sozinho dava uma falsa sensação de segurança:
 *
 *  - `test_the_access_role_list_is_exactly_the_eleven_it_replaced` fixa o
 *    **conteúdo** da constante, entrada a entrada e pela mesma ordem. É este
 *    que apanha a mutação acima — foi verificado: retirar `'FinancialDirector'`
 *    põe-no vermelho.
 *  - `test_every_seeded_role_matches_the_access_list` fixa o **acordo entre a
 *    constante e a porta**, percorrendo todos os papéis semeados nos dois
 *    sentidos. Este **não** apanha a mutação, e não pode: o `checkAccess()` lê a
 *    mesma constante, por isso tirar uma entrada muda os dois lados de uma vez.
 *    O que ele apanha é a constante e a porta **divergirem** — uma segunda
 *    lista à mão, um papel tratado à parte, um `hasAnyRole` onde devia estar
 *    `getRoleNames()->first()` (que foi o H2 desta revisão).
 */
class ProcessManagementAccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesSeeder::class);
    }

    public function test_every_seeded_role_matches_the_access_list(): void
    {
        $roles = Role::pluck('name')->all();

        // Controlo do controlo: com a lista vazia, ou com papéis a menos, o
        // teste passaria sem exercitar nada.
        $this->assertGreaterThan(15, count($roles));

        $shouldEnter = [];
        $shouldNotEnter = [];

        foreach ($roles as $role) {
            // O Trainee sai cedo do checkAccess() (modo mock) e não é governado
            // por esta lista — é uma excepção nomeada no próprio método.
            if ($role === 'Trainee') {
                continue;
            }

            $user = User::factory()->create();
            $user->assignRole($role);

            $status = $this->actingAs($user->fresh())->get('/processos')->getStatusCode();
            $entered = $status !== 404;

            $expected = in_array($role, ProcessManagementController::ACCESS_ROLES, true);

            if ($expected) {
                $shouldEnter[] = $role;
            } else {
                $shouldNotEnter[] = $role;
            }

            $this->assertSame(
                $expected,
                $entered,
                $expected
                    ? "«{$role}» está em ACCESS_ROLES e devia entrar em /processos (recebeu {$status})."
                    : "«{$role}» NÃO está em ACCESS_ROLES e não devia entrar em /processos (recebeu {$status})."
            );
        }

        // Os dois lados têm de ser exercitados: um teste que só visse recusas
        // passaria com a constante vazia.
        $this->assertNotEmpty($shouldEnter);
        $this->assertNotEmpty($shouldNotEnter);
    }

    /**
     * A lista é a MESMA que o `checkAccess()` tinha lá dentro — as onze
     * entradas, e só essas.
     *
     * Verificar duas pertenças (como fazia o teste original da F5) não protege
     * nada: bastava tirar uma terceira entrada para o defeito passar.
     */
    public function test_the_access_role_list_is_exactly_the_eleven_it_replaced(): void
    {
        $this->assertSame([
            'CreditManager',
            'CreditTeamManager',
            'CEO',
            'Consultant',
            'TeamDirector',
            'JuniorDistrictDirector',
            'Coordinator',
            'NationalCoordinator',
            'AdministrativeCoordinator',
            'OperationsDirector',
            'FinancialDirector',
        ], ProcessManagementController::ACCESS_ROLES);
    }

    /**
     * O papel que a F5 não alargou, dito à porta e não por dedução.
     *
     * Alargar uma lista de acesso do módulo de crédito a partir de uma fatia de
     * imobiliário é como as regressões de autorização entram.
     */
    public function test_the_real_estate_agent_is_still_kept_out(): void
    {
        $this->assertNotContains('RealEstateAgent', ProcessManagementController::ACCESS_ROLES);

        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');

        $this->actingAs($agent->fresh())->get('/processos')->assertNotFound();
    }
}
