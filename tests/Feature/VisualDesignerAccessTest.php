<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Http\Middleware\RestrictVisualDesigner;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\MidaDigest\MidaDigestService;
use App\Support\MidaAccess;
use App\Support\VisualDesignerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1437 — o «3D Designer» é negado por omissão (decisão André, 29/09): só a
 * página inicial, o perfil, o manual, a Mida e os assets visuais. A matriz
 * percorre TODAS as rotas web/api registadas, por isso uma rota nova fica
 * coberta sem ninguém a acrescentar aqui; a lista do que passa está fixada
 * por nome, para um alargamento ser uma decisão visível no diff.
 */
class VisualDesignerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        config()->set('services.mida.enabled', true);
        config()->set('services.mida.visual_assets_enabled', true);
        Mail::fake();
        Notification::fake();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** O papel como a migração o cria: só com a permissão dos assets. */
    private function designer(): User
    {
        $this->assertSame(['manage mida visual assets'], Role::findByName(VisualDesignerAccess::ROLE, 'web')->permissions->pluck('name')->all());

        return $this->userWithRole(VisualDesignerAccess::ROLE);
    }

    /** URI concreto de uma rota, com parâmetros que cumprem as suas restrições. */
    private function uriFor(RoutingRoute $route): string
    {
        return '/'.ltrim(preg_replace_callback('/\{(\w+)\??\}/', function ($match) use ($route) {
            $pattern = $route->wheres[$match[1]] ?? null;
            // A 1.ª alternativa de uma lista de literais (ex.: 'minuta|assinado|
            // identificacao', LF-100170): sem ela o URI não casava com a rota,
            // dava 404 do router e o middleware nem chegava a ser medido.
            $firstAlternative = $pattern !== null ? explode('|', $pattern)[0] : null;
            // LF-100512: um uuid para as rotas com ->whereUuid() (reuniões da Mida).
            foreach (array_filter(['1', 'bust', 'abc', 'a', '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', $firstAlternative]) as $candidate) {
                if ($pattern === null || preg_match('#^(?:'.$pattern.')$#', $candidate)) {
                    return $candidate;
                }
            }

            return '1';
        }, $route->uri()), '/');
    }

    public function test_every_route_outside_the_allowlist_refuses_the_designer(): void
    {
        $designer = $this->designer();
        $allowed = [];
        $notRefused = [];
        $checked = 0;
        $outsideGroups = [];

        foreach (Route::getRoutes() as $route) {
            $groups = $route->gatherMiddleware();
            if (! in_array('web', $groups, true) && ! in_array('api', $groups, true)) {
                // Fora dos grupos o middleware não corre: só o health check e a
                // debugbar (quando instalada) podem estar aqui.
                if (! str_starts_with($route->uri(), '_debugbar')) {
                    $outsideGroups[] = $route->uri();
                }

                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                if (VisualDesignerAccess::allowsRoute($route, $method)) {
                    $allowed[] = $route->getName() ?? $method.' '.$route->uri();

                    continue;
                }
                // LF-101103: cada pedido com o limitador vazio. As 12 rotas /publico/
                // de `public-token-action` (10/min por link) levam aqui todas o
                // token '1': desde o #1542 (LF-1773) as 11.ª e 12.ª davam 429 antes
                // de chegarem a este middleware, e nada se media nelas. Um 429 com
                // o limitador limpo continua a ser falha.
                Cache::flush();
                $response = $this->actingAs($designer)->call($method, $this->uriFor($route));
                $checked++;
                // 403 E a frase deste middleware: um 403 do próprio controlador
                // esconderia uma rota que o middleware deixou passar.
                $body = str_contains((string) $response->headers->get('Content-Type'), 'json')
                    ? (string) $response->json('message')
                    : (string) $response->getContent();
                if ($response->getStatusCode() !== 403 || ! str_contains($body, RestrictVisualDesigner::MESSAGE)) {
                    $notRefused[] = "{$method} {$route->uri()} → {$response->getStatusCode()}";
                }
            }
        }

        // Âncora: a matriz passou mesmo pelas rotas (centenas), incluindo as
        // de leads e comissões da api.
        $this->assertGreaterThan(500, $checked);
        $this->assertSame([], $notRefused);
        // LF-100512: os callbacks do worker das reuniões vivem fora dos grupos
        // (routes/mida_meet_callbacks.php): sem sessão nem utilizador, com o
        // token da reunião (a /authority verifica a autoridade do organizador) — não há designer que os possa chamar.
        // LF-100582: o /assistant é outro callback do worker, do mesmo ficheiro.
        // Também não tem sessão: exige o callback_token da reunião, a assinatura
        // HMAC do MIDA_MEET_WORKER_TOKEN, um nonce de uso único e a autoridade
        // atual do organizador. A sessão de uma designer não lhe dá acesso.
        // LF-1843: a porta de canais da Mida (routes/mida_meet_callbacks.php): sem
        // sessão, autentica pela assinatura HMAC do corpo e responde só ao
        // utilizador ligado a essa conta externa, só a consultar.
        // LF-100445: o callback do worker dos vídeos da Academia, pelo mesmo
        // motivo (routes/academy_video_callbacks.php, token do pedido).
        // LF-1560: o callback do serviço de sessões dos portais AT/SS
        // (routes/portal_robot_callbacks.php), sem sessão: autentica pela
        // assinatura HMAC do pedido, no controlador.
        sort($outsideGroups);
        $this->assertSame([
            'api/academia-videos/{uuid}',
            'api/mida-meet/{uuid}/assistant',
            'api/mida-meet/{uuid}/authority', 'api/mida-meet/{uuid}/events', 'api/mida-meet/{uuid}/minutes',
            'api/mida-meet/{uuid}/state',
            'internal/portal-robot/sessions/{uuid}/{kind}', 'mida/channel/inbound',
            // LF-101089 — the calls worker's client routes (signed like the channel doorway).
            'mida/phone/end', 'mida/phone/lookup', 'mida/phone/turn', 'mida/phone/verify', 'up',
        ], $outsideGroups);

        $allowed = array_values(array_unique($allowed));
        sort($allowed);
        $this->assertSame([
            'POST confirmar-password',
            'admin.mida-assets.activate',
            'admin.mida-assets.destroy',
            'admin.mida-assets.environment',
            'admin.mida-assets.file',
            'admin.mida-assets.index',
            'admin.mida-assets.preview',
            'admin.mida-assets.release-options',
            'admin.mida-assets.store',
            'cookies',
            'guided-tours.progress',
            'home',
            'homepage',
            'logout',
            'manual.index',
            'manual.show',
            'mida.conversations',
            'mida.conversations.destroy',
            'mida.conversations.messages',
            'mida.conversations.messages.stream',
            'mida.conversations.realtime-turns',
            'mida.conversations.show',
            'mida.conversations.store',
            'mida.conversations.title',
            'mida.digest',
            // LF-1737 — a página do evento só abre à conta do evento (o
            // controlador dá 404 a qualquer outra, designer incluída); a
            // fotografia da História da Mida segue quem usa a Mida. A entrada
            // (mida.event.enter) só responde a uma ligação assinada do evento.
            'mida.event.enter',
            'mida.event.health',
            'mida.event.show',
            'mida.event.stage',
            'mida.history.photo',
            'mida.realtime.report',
            'mida.realtime.session',
            'mida.realtime.tool',
            'mida.realtime.usage',
            'mida.speech.token',
            'mida.visual-assets.current',
            'mida.visual-assets.environment',
            'mida.visual-assets.file',
            'password.confirm',
            'password.update',
            'privacy-policy',
            'profile.destroy',
            'profile.edit',
            'profile.update',
            'terms-of-use',
            'verification.notice',
            'verification.send',
            'verification.verify',
        ], $allowed);
    }

    public function test_designer_opens_her_pages_and_is_refused_the_lead_centre(): void
    {
        $designer = $this->designer();
        $lead = Lead::create(['name' => 'Lead da bolsa', 'status' => 'novo']);

        // Âncora: a mesma rota abre a uma consultora — a recusa é do papel.
        $this->actingAs($this->userWithRole('Consultant'))->get(route('leads.index'))->assertOk();

        $this->actingAs($designer)->get(route('homepage'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Homepage/3DDesigner')
                ->where('restrictedToVisualAssets', true));
        $this->actingAs($this->userWithRole('Consultant'))->get(route('homepage'))
            ->assertInertia(fn ($page) => $page->where('restrictedToVisualAssets', false));
        $this->actingAs($designer)->get(route('privacy-policy'))->assertOk();
        $this->actingAs($designer)->get(route('profile.edit'))->assertOk();
        $this->actingAs($designer)->get(route('manual.index'))->assertOk();
        $this->actingAs($designer)->get(route('admin.mida-assets.index'))->assertOk();
        $this->actingAs($designer)->getJson(route('mida.conversations'))->assertOk();

        $this->actingAs($designer)->get(route('leads.index'))->assertForbidden()
            ->assertSee(RestrictVisualDesigner::MESSAGE);
        // Recusado antes do controlador: o lead continua na bolsa, sem dono.
        $this->actingAs($designer)->post('/leads/'.$lead->id.'/apanhar')->assertForbidden();
        $this->assertNull($lead->fresh()->owner_id);
        $this->actingAs($designer)->getJson('/api/news')->assertForbidden();
    }

    public function test_mida_gives_the_designer_no_business_data_tools(): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode([...MidaAccess::DEFAULT_ROLES, 'Consultant']),
            'type' => 'json',
        ]);
        $registry = app(MidaToolRegistry::class);
        $names = fn (User $user) => array_column(array_column($registry->definitionsForUser($user), 'function'), 'name');

        // Âncora: as ferramentas '*' de leads existem e chegam a uma consultora.
        $consultant = $this->userWithRole('Consultant');
        $this->assertContains('list_leads', $names($consultant));
        $this->assertContains('claim_lead', $registry->availableWriteTools($consultant));

        $designer = $this->designer();
        $this->assertTrue(MidaAccess::forUser($designer));
        $designerTools = $names($designer);
        $this->assertContains('search_user_manual', $designerTools);
        $this->assertSame([], array_values(array_diff($designerTools, VisualDesignerAccess::MIDA_TOOLS)));
        $this->assertSame([], $registry->availableWriteTools($designer));

        // A navegação não a manda para páginas que lhe dão 403.
        $this->assertTrue($registry->execute('navigate_platform', ['destination' => 'calendar'], $consultant)['ok']);
        $navigation = $registry->execute('navigate_platform', ['destination' => 'calendar'], $designer);
        $this->assertFalse($navigation['ok']);
        $this->assertStringContainsString('não faz parte do seu perfil', $navigation['content']);

        // Mesmo que o modelo invente a chamada, a execução recusa.
        $result = $registry->execute('list_leads', [], $designer);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Não tem permissão', $result['content']);
    }

    public function test_mida_digest_is_empty_for_the_designer(): void
    {
        $user = $this->userWithRole('Consultant');
        $lead = Lead::create(['name' => 'Lead parada', 'status' => 'novo', 'owner_id' => $user->id, 'assigned_consultant_id' => $user->id]);
        Lead::where('id', $lead->id)->update(['created_at' => now()->subDays(30)]);
        $service = app(MidaDigestService::class);

        // Âncora: como consultora, a lead parada aparece no resumo.
        Cache::flush();
        $this->assertNotSame([], $service->forUser($user));

        $user->syncRoles([VisualDesignerAccess::ROLE]);
        Cache::flush();
        $this->assertSame([], $service->forUser($user->fresh()));
    }

    public function test_ceo_registers_and_edits_a_designer_in_registo_interno(): void
    {
        $ceo = $this->userWithRole('CEO');
        $roleId = (string) Role::where('name', VisualDesignerAccess::ROLE)->value('id');

        $this->actingAs($ceo)->get(route('staff.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('roles', fn ($roles) => collect($roles)
                ->contains(fn ($role) => $role['name'] === VisualDesignerAccess::ROLE && ! $role['disabled'])));

        $email = 'designer-registo-7@invalid.example';
        $this->actingAs($ceo)->post(route('staff.store'), [
            'name' => 'Designer Registo',
            'email' => $email,
            'role' => $roleId,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $designer = User::where('email', $email)->firstOrFail();
        $this->assertSame([VisualDesignerAccess::ROLE], $designer->getRoleNames()->all());

        // Editar a ficha (o telefone; o nome não é editável) grava sem obrigar
        // a mudar o cargo.
        $this->actingAs($ceo)->get(route('staff.edit', $designer->id))->assertOk();
        $this->actingAs($ceo)->patch(route('staff.update', $designer->id), [
            'email' => $email,
            'role' => $roleId,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '913333337',
            'register_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('913333337', $designer->fresh()->phone_number);
        $this->assertSame([VisualDesignerAccess::ROLE], $designer->fresh()->getRoleNames()->all());

        // Só o CEO/SuperAdmin o atribui: uma direção (nível 2) regista
        // Consultores, mas não Designers 3D.
        $director = $this->userWithRole('OperationsDirector');
        $this->actingAs($director)->get(route('staff.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('roles', fn ($roles) => collect($roles)->contains(fn ($role) => $role['name'] === 'Consultant' && ! $role['disabled'])
                && collect($roles)->contains(fn ($role) => $role['name'] === VisualDesignerAccess::ROLE && $role['disabled'])));
        $this->actingAs($director)->post(route('staff.store'), [
            'name' => 'Designer Recusada',
            'email' => 'designer-recusada-8@invalid.example',
            'role' => $roleId,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ])->assertSessionHasErrors('role');
    }

    public function test_ceo_finds_the_designer_in_equipa_and_a_leader_moved_to_it_loses_the_team(): void
    {
        $ceo = $this->userWithRole('CEO');
        $designer = $this->designer();
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($ceo)->get(route('staff'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Staff/Display')
                // Âncora: os outros grupos continuam lá.
                ->where('consultants', fn ($list) => collect($list)->pluck('id')->contains($consultant->id))
                ->where('designers', fn ($list) => collect($list)->pluck('id')->all() === [$designer->id]));

        // Um Diretor de Equipa passa a Designer 3D: a equipa desfaz-se, como numa
        // despromoção, apesar de o nível 3 estar acima do 7.
        $leader = $this->userWithRole('TeamDirector');
        $member = User::factory()->create(['supervisor_id' => $leader->id]);
        $member->assignRole('Consultant');
        \App\Models\Supervision::create(['user_id' => $member->id, 'supervisor_id' => $leader->id, 'start_date' => now()->subYear(), 'end_date' => null]);

        $this->actingAs($ceo)->patch(route('staff.update', $leader->id), [
            'email' => $leader->email,
            'role' => (string) Role::where('name', VisualDesignerAccess::ROLE)->value('id'),
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame([VisualDesignerAccess::ROLE], $leader->fresh()->getRoleNames()->all());
        $this->assertNull($member->fresh()->supervisor_id);
        $this->assertNotNull(\App\Models\Supervision::where('user_id', $member->id)->where('supervisor_id', $leader->id)->value('end_date'));
    }
}
