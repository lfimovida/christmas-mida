<?php

namespace Tests\Feature;

use App\Http\Controllers\AcademyModulesController;
use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * LF-100190 — AcademyModulesController::authorizeVideoScope() autorizava por
 * omissão: sem utilizador passava, e qualquer cargo que não fosse Formando
 * passava. Por HTTP o `role:` da rota tapava esses dois caminhos, mas uma
 * chamada por outro caminho (outra rota, um job) via todos os vídeos.
 *
 * Agora a guarda recusa por omissão e a lista de quem vê qualquer módulo é UMA
 * só: a do `role:` da rota (sem o Formando, que tem o seu percurso). Acrescentar
 * um papel à rota é, de propósito, dar-lhe os vídeos; o que a guarda defende
 * sozinha é o pedido sem sessão, o cargo fora da rota e o percurso do Formando.
 *
 * Os testes de HTTP fixam a matriz da rota; os de chamada direta fixam a guarda
 * do controlador sem a rede do middleware, que é o que o cartão pede.
 */
class AcademyModuleVideoScopeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Os cargos que veem qualquer módulo. Norte/Sul entram como o Coordenador
     * (LF-100326: já abriam /academia/modulos, e o leitor mandava-os para casa).
     */
    private const UNRESTRICTED = [
        'AcademyDirector', 'CEO', 'SuperAdmin', 'OperationsDirector',
        'NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator',
        'AdministrativeCoordinator', 'Trainer',
    ];

    /** Cargos fora da rota — a guarda do controlador tem de os recusar sozinha. */
    private const OUTSIDE = [
        'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'FinancialDirector',
        'MarketingDirector', 'CreditManager', 'CreditTeamManager',
        'RealEstateManager', 'RealEstateAgent', 'Inactive',
    ];

    private AcademyModuleVideo $video;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        Storage::fake('private');

        $module = AcademyModule::create(['nome' => 'Módulo de Diretor', 'tipo' => 'diretor_equipa', 'ordem' => 0]);
        $this->video = $module->videos()->create([
            'titulo' => 'Aula', 'path' => 'academy/module-videos/de.mp4', 'original_name' => 'de.mp4',
            'mime_type' => 'video/mp4', 'size' => 5, 'ordem' => 0,
        ]);
        Storage::disk('private')->put($this->video->path, 'bytes');
    }

    private function userWith(?string $role): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function traineeWithCargo(string $cargo): User
    {
        $user = $this->userWith('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Formando '.$cargo,
            'email' => 'formando'.uniqid().'@teste.pt',
            'contacto' => '912345678',
            'cargo_pretendido' => $cargo,
            'status' => 'in_training',
        ]);
        AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'registration_date' => now()->toDateString(),
        ]);

        return $user;
    }

    /** Chama o controlador sem o middleware da rota; devolve o código HTTP (200 = passou). */
    private function directStatus(): int
    {
        try {
            app(AcademyModulesController::class)->streamVideo($this->video->id);

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    }

    /** Âncora dos testes de chamada direta: a mesma chamada deixa passar o CEO. */
    private function assertDirectAnchor(): void
    {
        $this->actingAs($this->userWith('CEO'));
        $this->assertSame(200, $this->directStatus(), 'A chamada direta tem de servir o vídeo a quem pode.');
    }

    public function test_por_http_os_cargos_da_gestao_e_formadores_veem_qualquer_modulo(): void
    {
        foreach (self::UNRESTRICTED as $role) {
            $this->actingAs($this->userWith($role))
                ->get(route('academy.modules.videos.stream', $this->video->id))
                ->assertOk();
        }
    }

    public function test_por_http_o_formando_so_ve_o_seu_percurso(): void
    {
        $this->actingAs($this->traineeWithCargo('Diretor de Equipa'))
            ->get(route('academy.modules.videos.stream', $this->video->id))
            ->assertOk();

        $this->actingAs($this->traineeWithCargo('Consultor'))
            ->get(route('academy.modules.videos.stream', $this->video->id))
            ->assertForbidden();
    }

    /** O furo do cartão: «qualquer cargo que não seja Trainee passa». */
    public function test_a_guarda_recusa_sozinha_cada_cargo_fora_da_lista(): void
    {
        $this->assertDirectAnchor();

        foreach (self::OUTSIDE as $role) {
            $this->actingAs($this->userWith($role));

            $this->assertSame(403, $this->directStatus(), "{$role} passou a guarda do vídeo.");
        }
    }

    public function test_a_guarda_recusa_utilizador_sem_cargo(): void
    {
        $this->assertDirectAnchor();

        $this->actingAs($this->userWith(null));

        $this->assertSame(403, $this->directStatus());
    }

    /** O outro furo do cartão: «sem sessão passa». */
    public function test_a_guarda_recusa_pedido_sem_sessao(): void
    {
        $this->assertDirectAnchor();

        Auth::logout();
        $this->assertNull(Auth::user());

        $this->assertSame(403, $this->directStatus());
    }

    /** A guarda e a rota são uma lista só: cada papel de seeder cai do mesmo lado nas duas. */
    public function test_a_guarda_e_a_rota_admitem_os_mesmos_cargos(): void
    {
        $this->assertContains('NorthCoordinator', AcademyModulesController::unrestrictedVideoRoles());

        foreach (array_merge(self::UNRESTRICTED, self::OUTSIDE) as $role) {
            $this->assertSame(
                in_array($role, self::UNRESTRICTED, true),
                in_array($role, AcademyModulesController::unrestrictedVideoRoles(), true),
                $role
            );
        }
    }

    /** Se a rota perder o `role:`, a guarda fecha (403) e diz porquê — nunca abre, nunca um 500 mudo. */
    public function test_rota_sem_role_fecha_e_regista_o_motivo(): void
    {
        $this->assertDirectAnchor();

        Exceptions::fake();
        $route = Route::getRoutes()->getByName('academy.modules.videos.stream');
        $route->action['middleware'] = ['auth'];

        $this->actingAs($this->userWith('CEO'));
        $this->assertSame(403, $this->directStatus());

        // O Formando continua no seu percurso: não depende da lista da rota.
        $this->actingAs($this->traineeWithCargo('Diretor de Equipa'));
        $this->assertSame(200, $this->directStatus());

        Exceptions::assertReported(fn (\LogicException $e) => str_contains($e->getMessage(), 'academy.modules.videos.stream deixou de declarar'));
    }

    /** Com dois `role:` a rota exige os dois: a guarda usa a interseção, nunca a união. */
    public function test_com_dois_role_a_guarda_segue_a_intersecao(): void
    {
        $route = Route::getRoutes()->getByName('academy.modules.videos.stream');
        $route->action['middleware'] = array_merge((array) $route->action['middleware'], ['role:CEO|Trainer|Trainee']);

        $this->assertEqualsCanonicalizing(['CEO', 'Trainer'], AcademyModulesController::unrestrictedVideoRoles());

        $this->actingAs($this->userWith('CEO'));
        $this->assertSame(200, $this->directStatus());
        $this->actingAs($this->userWith('OperationsDirector'));
        $this->assertSame(403, $this->directStatus());
    }

    public function test_a_guarda_continua_a_deixar_passar_quem_pode(): void
    {
        foreach (self::UNRESTRICTED as $role) {
            $this->actingAs($this->userWith($role));
            $this->assertSame(200, $this->directStatus(), "{$role} devia ver o vídeo.");
        }

        $this->actingAs($this->traineeWithCargo('Diretor de Equipa'));
        $this->assertSame(200, $this->directStatus());

        $this->actingAs($this->traineeWithCargo('Consultor'));
        $this->assertSame(403, $this->directStatus());
    }
}
