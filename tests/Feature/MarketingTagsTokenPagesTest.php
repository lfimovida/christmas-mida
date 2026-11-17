<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Support\MarketingTagsScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100874 — as tags de marketing nunca correm nas páginas de token do cliente.
 *
 * O gtag('config') e o fbq('track','PageView') mandam o URL da página à Google
 * e à Meta, e nestas páginas o token do URL é a única credencial (o
 * /publico/docs serve o Cartão de Cidadão dos titulares). Sem os IDs na
 * página, o tracking.js não carrega nada, haja ou não consentimento.
 */
class MarketingTagsTokenPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'tracking.google_ads_id' => 'AW-TESTE-100874',
            'tracking.google_ads_conversion_label' => 'ROTULO-TESTE-100874',
            'tracking.meta_pixel_id' => 'PIXEL-TESTE-100874',
        ]);
    }

    private function closedProposal(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        $gc = User::factory()->create();

        // Fechado: as duas páginas abrem (a dizer que o link já não serve) sem
        // precisarem do resto do processo, e usam o layout de sempre.
        return Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $gc->id,
            'credit_manager_id' => $gc->id, 'stage' => 'Cancelado', 'priority' => 'media',
            'number' => 'C-' . Str::random(6),
            'docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay(),
            'bank_choice_token' => Str::random(64),
        ]);
    }

    private function assertNoTagIds($response): void
    {
        $response->assertOk()
            ->assertSee('window.__lfTracking = {}', false)
            ->assertSee('<meta name="referrer" content="no-referrer">', false)
            ->assertDontSee('AW-TESTE-100874', false)
            ->assertDontSee('ROTULO-TESTE-100874', false)
            ->assertDontSee('PIXEL-TESTE-100874', false);
    }

    public function test_the_documents_page_of_a_token_link_gets_no_tag_ids(): void
    {
        $proposal = $this->closedProposal();

        $this->assertNoTagIds($this->get('/publico/docs/' . $proposal->docs_request_token));
    }

    public function test_the_bank_choice_page_of_a_token_link_gets_no_tag_ids(): void
    {
        $proposal = $this->closedProposal();

        $this->assertNoTagIds($this->get('/publico/escolha/' . $proposal->bank_choice_token));
    }

    /** A outra metade: onde as conversões nascem, as tags continuam. */
    public function test_a_public_simulator_still_gets_the_tag_ids(): void
    {
        $this->get(route('simulate.vp.public'))
            ->assertOk()
            ->assertSee('AW-TESTE-100874', false)
            ->assertSee('PIXEL-TESTE-100874', false)
            ->assertDontSee('<meta name="referrer" content="no-referrer">', false);
    }

    /**
     * Guarda para as rotas que vierem: TODA a rota GET com {token} (hoje
     * /publico/docs, /escolha, /rgpd, /cpcv-imobiliario, /marketing/confirmar,
     * reset-password, …) fica sem tags, pela rota e não por uma lista.
     */
    public function test_every_get_route_with_a_token_parameter_is_tag_free(): void
    {
        $checked = 0;

        /** @var RoutingRoute $route */
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || ! in_array('token', $route->parameterNames(), true)) {
                continue;
            }

            $uri = preg_replace('/\{token\??\}/', str_repeat('a', 64), $route->uri());
            $uri = preg_replace('/\{[^}]+\}/', '1', $uri);
            $request = Request::create('/' . ltrim($uri, '/'));
            $route->bind($request);
            $request->setRouteResolver(fn () => $route);

            $this->assertFalse(MarketingTagsScope::allowsTagsOn($request), "Tags allowed on {$route->uri()}");
            $checked++;
        }

        $this->assertGreaterThanOrEqual(20, $checked, 'The guard must actually walk the public token routes.');
    }

    public function test_the_path_rule(): void
    {
        foreach (['publico/docs/abc', 'publico/escolha/x/fine/2', 'publico', 'publico/simulacoes', 'publico/simulacoes/consulta/3', '/publico/rgpd/x'] as $path) {
            $this->assertFalse(MarketingTagsScope::allowsTagsOnPath($path), $path);
        }
        foreach (['publico/simular/vida-pleno', 'publico/simular', '/', 'cookies', 'imoveis/123', 'publico-x'] as $path) {
            $this->assertTrue(MarketingTagsScope::allowsTagsOnPath($path), $path);
        }
    }
}
