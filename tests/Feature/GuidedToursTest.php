<?php

namespace Tests\Feature;

use App\Models\GuidedTourProgress;
use App\Models\ManualArticle;
use App\Models\User;
use App\Services\Mida\MidaManualService;
use App\Services\Mida\MidaToolRegistry;
use App\Support\ProcessManagementAccess;
use Database\Seeders\ManualArticlesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1553 — visitas guiadas: o que o servidor decide.
 *
 *  • Desligado por omissão (GUIDED_TOURS_ENABLED): sem prop, sem gravação.
 *  • Ligado: cada pessoa recebe as visitas das páginas que a função dela
 *    abre, com os passos da função dela; nunca o formando (modo de treino).
 *  • Progresso por pessoa (visto / saltado + versão), e a versão nova volta a
 *    abrir a visita de primeiro acesso.
 *  • O manual mostra «Ver visita guiada» no artigo mapeado, e a Mida dá o
 *    link do artigo e, quando há visita, o link da visita.
 *
 * O motor no browser (âncoras em falta, modal/cookies, teclado) está em
 * tests/js/guidedTourEngine.test.mjs.
 */
class GuidedToursTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** O prop partilhado `guidedTours` de uma página autenticada qualquer. */
    private function sharedTours(User $user): ?array
    {
        $tours = 'unset';
        $this->actingAs($user)->get(route('manual.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$tours) {
                $tours = $page->toArray()['props']['guidedTours'] ?? null;
            });

        return $tours;
    }

    public function test_off_by_default_no_prop_and_no_recording(): void
    {
        $this->assertFalse((bool) config('guided_tours.enabled'), 'premissa: o flag nasce desligado');
        $user = $this->userWithRole('Consultant');

        $this->assertNull($this->sharedTours($user));
        $this->actingAs($user)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'seen'])->assertNotFound();
        $this->assertSame(0, GuidedTourProgress::count());
    }

    public function test_on_a_consultant_gets_the_homepage_and_credit_tours(): void
    {
        config(['guided_tours.enabled' => true]);
        $tours = $this->sharedTours($this->userWithRole('Consultant'));

        $this->assertSame(['pagina-inicial', 'processos-de-credito'], array_keys($tours['tours']));
        $home = $tours['tours']['pagina-inicial'];
        $this->assertSame(1, $home['version']);
        $this->assertTrue($home['auto']);
        $this->assertSame('/pagina-inicial?visita=pagina-inicial', $home['url']);
        $this->assertContains('homepage-quick-actions', array_column($home['steps'], 'anchor'));
        $this->assertFalse($tours['tours']['processos-de-credito']['auto'], 'a dos processos só abre a pedido');
        $this->assertSame([], $tours['progress']);
    }

    public function test_the_credit_tour_follows_the_page_the_role_can_open(): void
    {
        config(['guided_tours.enabled' => true]);
        $user = $this->userWithRole('Trainer');
        $this->assertFalse(ProcessManagementAccess::allows($user), 'premissa: o formador não abre /processos');

        $tours = $this->sharedTours($user);

        $this->assertSame(['pagina-inicial'], array_keys($tours['tours']));
        $this->actingAs($user)->postJson(route('guided-tours.progress', 'processos-de-credito'), ['status' => 'seen'])->assertNotFound();
    }

    public function test_never_for_the_trainee_mock_mode_nor_an_inactive_account(): void
    {
        config(['guided_tours.enabled' => true]);

        foreach (['Trainee', 'Inactive'] as $role) {
            $user = $this->userWithRole($role);
            $this->assertNull(\App\Support\GuidedTours::forUser($user), $role);
            // A conta inativa já é recusada antes (EnsureUserIsActive, 403).
            $status = $this->actingAs($user)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'seen'])->status();
            $this->assertSame($role === 'Inactive' ? 403 : 404, $status, $role);
        }
        $this->assertSame(0, GuidedTourProgress::count());
    }

    public function test_steps_are_narrowed_per_role(): void
    {
        config([
            'guided_tours.enabled' => true,
            'guided_tours.tours' => ['pagina-inicial' => [
                'version' => 1, 'title' => 'Página inicial', 'route' => 'homepage', 'page' => 'Homepage/', 'auto' => true,
                'steps' => [
                    ['anchor' => 'para-todos', 'title' => 'A', 'body' => 'a'],
                    ['anchor' => 'so-consultor', 'title' => 'B', 'body' => 'b', 'roles' => ['Consultant']],
                    ['anchor' => 'menos-ceo', 'title' => 'C', 'body' => 'c', 'except_roles' => ['CEO']],
                ],
            ]],
        ]);

        $anchors = fn (string $role) => array_column(
            \App\Support\GuidedTours::available($this->userWithRole($role))['pagina-inicial']['steps'], 'anchor');

        $this->assertSame(['para-todos', 'so-consultor', 'menos-ceo'], $anchors('Consultant'));
        $this->assertSame(['para-todos'], $anchors('CEO'));
        $this->assertSame(['para-todos', 'menos-ceo'], $anchors('TeamDirector'));
    }

    public function test_progress_is_stored_per_person_with_the_tour_version(): void
    {
        config(['guided_tours.enabled' => true]);
        $ana = $this->userWithRole('Consultant');
        $rui = $this->userWithRole('Consultant');

        $this->actingAs($ana)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'skipped'])
            ->assertOk()->assertExactJson(['key' => 'pagina-inicial', 'version' => 1, 'status' => 'skipped']);
        $this->actingAs($ana)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'seen'])->assertOk();

        $this->assertSame(1, GuidedTourProgress::count(), 'uma linha por pessoa e visita');
        $this->assertSame(['pagina-inicial' => ['version' => 1, 'status' => 'seen']], $this->sharedTours($ana)['progress']);
        $this->assertSame([], $this->sharedTours($rui)['progress'], 'o progresso da Ana não é o do Rui');
    }

    public function test_a_new_tour_version_is_reported_against_the_old_progress(): void
    {
        config(['guided_tours.enabled' => true]);
        $user = $this->userWithRole('Consultant');
        $this->actingAs($user)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'seen'])->assertOk();

        config(['guided_tours.tours.pagina-inicial.version' => 2]);
        $tours = $this->sharedTours($user);

        // O browser compara as duas (shouldAutoStart): 1 < 2 abre outra vez.
        $this->assertSame(2, $tours['tours']['pagina-inicial']['version']);
        $this->assertSame(1, $tours['progress']['pagina-inicial']['version']);

        $this->actingAs($user)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'skipped'])->assertOk();
        $this->assertSame(2, GuidedTourProgress::firstOrFail()->version, 'grava a versão que viu');
    }

    public function test_bad_status_or_unknown_tour_is_refused(): void
    {
        config(['guided_tours.enabled' => true]);
        $user = $this->userWithRole('Consultant');

        $this->actingAs($user)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'done'])->assertUnprocessable();
        $this->actingAs($user)->postJson(route('guided-tours.progress', 'nao-existe'), ['status' => 'seen'])->assertNotFound();
        $this->assertSame(0, GuidedTourProgress::count());
    }

    public function test_the_mapped_manual_article_offers_the_tour(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        ManualArticle::whereIn('seed_slug', ['processos-de-credito', 'clientes'])->update(['status' => 'published', 'is_general' => true]);
        $user = $this->userWithRole('Consultant');

        $tourOf = function (string $seedSlug) use ($user) {
            $slug = ManualArticle::where('seed_slug', $seedSlug)->value('slug');
            $tour = 'unset';
            $this->actingAs($user)->get(route('manual.show', $slug))->assertOk()
                ->assertInertia(function (Assert $page) use (&$tour) {
                    $tour = $page->toArray()['props']['tour'];
                });

            return $tour;
        };

        $this->assertNull($tourOf('processos-de-credito'), 'desligado: sem botão');

        config(['guided_tours.enabled' => true]);
        $this->assertSame(
            ['key' => 'processos-de-credito', 'title' => 'Processos de crédito', 'url' => '/processos?visita=processos-de-credito'],
            $tourOf('processos-de-credito')
        );
        $this->assertNull($tourOf('clientes'), 'artigo sem visita');

        // O admin mudou o slug: o mapa segue o seed_slug.
        ManualArticle::where('seed_slug', 'processos-de-credito')->update(['slug' => 'gestao-de-processos']);
        $this->assertSame('processos-de-credito', $tourOf('processos-de-credito')['key']);
    }

    private function fakeManualHit(?string $seedSlug, string $slug): void
    {
        $this->app->instance(MidaManualService::class, new class($seedSlug, $slug) extends MidaManualService
        {
            public function __construct(private ?string $seed, private string $articleSlug) {}

            public function search(string $query, array $userRoleNames = [], ?int $topK = null, ?float $minScore = null, bool $throwOnFailure = false): array
            {
                return [[
                    'title' => 'Processos de Crédito', 'slug' => $this->articleSlug, 'seed_slug' => $this->seed,
                    'content' => 'O painel concentra o acompanhamento dos processos.', 'score' => 0.9,
                    'citation' => 'Manual: Processos de Crédito',
                ]];
            }
        });
    }

    private function manualTool(User $user): array
    {
        $result = app(MidaToolRegistry::class)->execute('search_user_manual', ['query' => 'como crio um processo de crédito?'], $user);
        $this->assertTrue($result['ok']);

        return json_decode($result['content'], true);
    }

    public function test_mida_manual_answer_links_the_article_and_offers_the_tour(): void
    {
        $this->fakeManualHit('processos-de-credito', 'processos-de-credito');
        $consultant = $this->userWithRole('Consultant');

        // Desligado: a resposta é a de antes do LF-1553 (sem link nem oferta).
        $off = $this->manualTool($consultant);
        $this->assertSame(['source', 'title', 'slug', 'relevance', 'text'], array_keys($off['passages'][0]));
        $this->assertSame('Responda apenas com base nestes excertos e cite o artigo do manual (título). Se não bastarem, diga-o.', $off['note']);

        config(['guided_tours.enabled' => true]);
        $on = $this->manualTool($consultant);
        $this->assertSame('/manual/processos-de-credito', $on['passages'][0]['url'], 'ligado: o link do artigo');
        $this->assertSame('/processos?visita=processos-de-credito', $on['passages'][0]['tour_url']);
        $this->assertStringContainsString('Quer que lhe mostre?', $on['note']);

        // A função que não abre /processos recebe o artigo, nunca a visita.
        $trainer = $this->userWithRole('Trainer');
        $this->assertArrayNotHasKey('tour_url', $this->manualTool($trainer)['passages'][0]);
    }

    public function test_the_3d_designer_gets_the_homepage_tour_and_its_progress_is_saved(): void
    {
        // Revisão do #793: a visita era oferecida, mas o «visto» dava 403 no
        // RestrictVisualDesigner e a visita abria em cada visita.
        config(['guided_tours.enabled' => true]);
        $designer = $this->userWithRole(\App\Support\VisualDesignerAccess::ROLE);
        $this->assertArrayHasKey('pagina-inicial', \App\Support\GuidedTours::available($designer));

        $this->actingAs($designer)->postJson(route('guided-tours.progress', 'pagina-inicial'), ['status' => 'seen'])->assertOk();
        $this->assertSame(['pagina-inicial' => ['version' => 1, 'status' => 'seen']],
            \App\Support\GuidedTours::forUser($designer)['progress']);
    }

    public function test_mida_offers_search_user_manual_in_chat_to_every_active_role(): void
    {
        $registry = app(MidaToolRegistry::class);
        $roles = Role::pluck('name')->reject(fn ($r) => $r === 'Inactive')->values();
        $this->assertGreaterThan(10, $roles->count(), 'premissa: o RolesSeeder correu');

        foreach ($roles as $role) {
            $names = array_column(array_column($registry->definitionsForUser($this->userWithRole($role)), 'function'), 'name');
            $this->assertContains('search_user_manual', $names, $role);
        }
    }
}
