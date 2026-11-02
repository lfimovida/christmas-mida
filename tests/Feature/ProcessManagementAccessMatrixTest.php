<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\ProcessManagementAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quem entra em `/processos` — a matriz (L3 da revisão da LF-100244).
 *
 * A LF-100244 extraiu a lista de papéis do `checkAccess()` para uma
 * `public const ACCESS_ROLES` (desde a LF-100338, `ProcessManagementAccess::ROLES`), porque o módulo de Imobiliário precisa de fazer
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
 *  - `test_the_access_role_list_is_exactly_the_one_checkaccess_uses` fixa o
 *    **conteúdo** da constante, entrada a entrada e pela mesma ordem. É este
 *    que apanha a mutação acima — foi verificado: retirar `'FinancialDirector'`
 *    põe-no vermelho.
 *  - `test_every_seeded_role_matches_the_access_list` fixa o **acordo entre a
 *    constante e a porta**, percorrendo todos os papéis semeados nos dois
 *    sentidos. Este **não** apanha a mutação, e não pode: o `checkAccess()` lê a
 *    mesma constante, por isso tirar uma entrada muda os dois lados de uma vez.
 *    O que ele apanha é a constante e a porta divergirem **na lista** — uma
 *    segunda lista escrita à mão, ou um papel tratado à parte.
 *  - `test_the_door_reads_the_first_role_not_any_role` fixa o **predicado** que
 *    a porta usa, e é preciso um teste próprio para isso.
 *
 * **O que a matriz NÃO apanha, dito porque já foi afirmado ao contrário.** Uma
 * versão anterior deste cabeçalho dizia que a matriz apanhava «um `hasAnyRole`
 * onde devia estar `getRoleNames()->first()`». **Não apanha, e não pode:** a
 * matriz atribui **um papel por utilizador**, e com um papel só os dois
 * predicados são indistinguíveis. Medido — mutar o `checkAccess()` para
 * `hasAnyRole` deixava a matriz verde. Daí o terceiro teste, que dá dois papéis
 * ao mesmo utilizador e fica vermelho com essa mutação.
 *
 * Um docblock que promete uma rede que não tem é o mesmo defeito que esta fatia
 * anda a perseguir, só que vestido de forma tranquilizadora.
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
            // 200 only: the Inactive role (main) is redirected away (302) before
            // it ever reaches the door, and that is not "entering" either.
            $entered = $status === 200;

            $expected = in_array($role, ProcessManagementAccess::ROLES, true);

            if ($expected) {
                $shouldEnter[] = $role;
            } else {
                $shouldNotEnter[] = $role;
            }

            $this->assertSame(
                $expected,
                $entered,
                $expected
                    ? "«{$role}» está em ProcessManagementAccess::ROLES e devia entrar em /processos (recebeu {$status})."
                    : "«{$role}» NÃO está em ProcessManagementAccess::ROLES e não devia entrar em /processos (recebeu {$status})."
            );
        }

        // Os dois lados têm de ser exercitados: um teste que só visse recusas
        // passaria com a constante vazia.
        $this->assertNotEmpty($shouldEnter);
        $this->assertNotEmpty($shouldNotEnter);
    }

    /**
     * A lista é a MESMA que o `checkAccess()` tinha lá dentro — as onze
     * entradas — mais as que a LF-100326 (Coordenadores Norte/Sul) e a
     * LF-100338 (o Trainee, antes uma excepção à parte) lhe juntaram, e só essas.
     *
     * Verificar duas pertenças (como fazia o teste original da F5) não protege
     * nada: bastava tirar uma terceira entrada para o defeito passar.
     */
    public function test_the_access_role_list_is_exactly_the_one_checkaccess_uses(): void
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
            'NorthCoordinator',
            'SouthCoordinator',
            'AdministrativeCoordinator',
            'OperationsDirector',
            'FinancialDirector',
            'Trainee',
        ], ProcessManagementAccess::ROLES);
    }

    /**
     * A porta lê o PRIMEIRO papel, não «algum» papel.
     *
     * Este código base tem utilizadores com mais do que um papel por desenho (o
     * comentário do `canEditProposal` di-lo), e o `checkAccess()` decide por
     * `getRoleNames()->first()`. Um utilizador cujo primeiro papel está fora da
     * lista **não entra**, mesmo que um segundo papel esteja dentro.
     *
     * É este teste, e só este, que fica vermelho se alguém trocar o predicado
     * por `hasAnyRole()` — a matriz papel a papel não distingue os dois.
     */
    public function test_the_door_reads_the_first_role_not_any_role(): void
    {
        // A premissa é «o 1.º papel do utilizador está fora da lista e o 2.º
        // dentro». Quem fica em 1.º depende da ordem dos ids dos papéis, e essa
        // depende da suite: um teste anterior que crie o CEO antes do
        // RolesSeeder põe-no à frente do SuperAdmin. Por isso o par não é fixo:
        // procura-se, entre os papéis fora da lista que a porta recusa com 404,
        // um que fique MESMO em 1.º ao lado de um papel da lista, e afirma-se a
        // premissa no utilizador real antes de bater à porta.
        $inside = array_values(array_diff(ProcessManagementAccess::ROLES, ['Trainee']));
        // Fora da lista e recusados pela própria porta (o Inativo e o 3D
        // Designer são parados antes dela, por outras guardas).
        $outside = Role::whereNotIn('name', [...ProcessManagementAccess::ROLES, 'Inactive', \App\Support\VisualDesignerAccess::ROLE])
            ->orderBy('name')->pluck('name')->all();
        $this->assertContains('SuperAdmin', $outside);

        $user = null;
        foreach ($outside as $out) {
            foreach ($inside as $in) {
                $candidate = User::factory()->create();
                $candidate->assignRole($out);
                $candidate->assignRole($in);
                $candidate = $candidate->fresh();
                if ($candidate->getRoleNames()->first() === $out) {
                    $user = $candidate;
                    break 2;
                }
                $candidate->delete();
            }
        }
        $this->assertNotNull($user, 'nenhum par (fora da lista, dentro da lista) com o de fora em 1.º: o teste não provaria nada');

        // As duas premissas, afirmadas no utilizador que vai bater à porta.
        $first = $user->getRoleNames()->first();
        $this->assertNotContains($first, ProcessManagementAccess::ROLES);
        $this->assertTrue($user->hasAnyRole(ProcessManagementAccess::ROLES));
        $this->assertCount(2, $user->getRoleNames());

        $this->actingAs($user)->get('/processos')->assertNotFound();
    }

    /**
     * O papel que a F5 não alargou, dito à porta e não por dedução.
     *
     * Alargar uma lista de acesso do módulo de crédito a partir de uma fatia de
     * imobiliário é como as regressões de autorização entram.
     */
    public function test_the_real_estate_agent_is_still_kept_out(): void
    {
        $this->assertNotContains('RealEstateAgent', ProcessManagementAccess::ROLES);

        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');

        $this->actingAs($agent->fresh())->get('/processos')->assertNotFound();
    }
}
