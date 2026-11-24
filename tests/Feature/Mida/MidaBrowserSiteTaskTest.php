<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Browser\MidaBrowser;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1676 (demo 12/11) — a Mida vai a um site PÚBLICO de seguradora da lista
 * aprovada (Admin → Definições Gerais) e descarrega para o computador da
 * pessoa os documentos de um produto. Sem apólice, sem postbacks, mesmas
 * recusas que o portal; o resumo diz o nome e o URL de origem de cada ficheiro.
 * Os testes não afirmam o juízo do modelo: só o que o servidor aceita, recusa
 * e diz ao modelo.
 */
class MidaBrowserSiteTaskTest extends TestCase
{
    use RefreshDatabase;

    private const WWW = 'www.realvidaseguros.pt';

    private const PRODUCT = 'https://www.realvidaseguros.pt/particulares/seguros-de-vida/real-habitacao';

    private User $ceo;

    private MidaConversation $conversation;

    private \stdClass $model;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mida.enabled' => true,
            'services.mida.browser_enabled' => true,
            'services.mida.browser_hosts' => 'online.realvidaseguros.pt',
            'services.mida.browser_start_url' => 'https://online.realvidaseguros.pt/AreaReservada/',
            'services.mida.browser_allow_postback' => true,
            'services.mida.browser_roles' => 'CEO,AdministrativeCoordinator,MarketingDirector',
            'services.mida.browser_sites' => self::WWW,
            'services.mida.browser_max_steps' => 25,
        ]);
        foreach (['CEO', 'SuperAdmin', 'Consultant', 'AdministrativeCoordinator', 'MarketingDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');
        $this->conversation = MidaConversation::create(['user_id' => $this->ceo->id, 'title' => 'Teste']);

        $this->model = new \stdClass;
        $this->model->queue = [];
        $this->model->seen = [];
        $this->app->instance(MidaProvider::class, new class($this->model) implements MidaProvider
        {
            public function __construct(private \stdClass $model) {}

            public function chat(array $messages, array $tools = []): array
            {
                $this->model->seen[] = $messages;
                [$name, $args] = array_shift($this->model->queue) ?? ['finish', ['summary' => 'Terminei.']];

                return ['content' => '', 'tool_calls' => [['id' => 'c1', 'name' => $name, 'arguments' => json_encode($args)]],
                    'finish_reason' => 'tool_calls', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        });
    }

    private function startSite(array $args = ['request' => 'documentos do Real Habitação'], ?User $user = null): array
    {
        $registry = app(MidaToolRegistry::class);
        $registry->forConversation($this->conversation->id);

        return $registry->execute(MidaBrowser::SITE_TOOL, $args, $user ?? $this->ceo);
    }

    private function runId(): string
    {
        $result = $this->startSite();
        $this->assertTrue($result['ok'], json_encode($result));

        return $result['navigation']['run_id'];
    }

    private function page(array $links, string $url = self::PRODUCT, string $text = 'Real Habitação SINTETICO-PAGINA'): array
    {
        return ['url' => $url, 'title' => 'Real Habitação', 'text' => $text, 'links' => $links];
    }

    private function step(string $runId, array $observation)
    {
        return $this->actingAs($this->ceo)->postJson("/web-api/mida/browser-runs/{$runId}/step", ['observation' => $observation]);
    }

    private function toolNames(User $user): array
    {
        return array_map(fn ($d) => $d['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($user));
    }

    /** Os links da página do produto, como a André viu no Chrome (PDFs no mesmo host). */
    private function productLinks(): array
    {
        $doc = fn (string $sha) => 'https://www.realvidaseguros.pt/documentos/'.$sha.'.pdf';

        return [
            ['n' => 1, 'text' => 'Download Brochura', 'href' => $doc(str_repeat('a', 40)), 'kind' => 'href'],
            ['n' => 2, 'text' => 'Download Informações Pré-contratuais', 'href' => $doc(str_repeat('b', 40)), 'kind' => 'href'],
            ['n' => 3, 'text' => 'Download Condições Gerais', 'href' => $doc(str_repeat('c', 40)), 'kind' => 'href'],
            ['n' => 4, 'text' => 'Política de Privacidade', 'href' => $doc(str_repeat('d', 40)), 'kind' => 'href'],
        ];
    }

    private function adminForm(array $extra = []): array
    {
        return [
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO'],
        ] + $extra;
    }

    public function test_the_tool_is_hidden_when_the_flag_is_off_or_the_role_is_not_listed(): void
    {
        $this->assertContains(MidaBrowser::SITE_TOOL, $this->toolNames($this->ceo));

        $consultant = User::factory()->create(['can_access_insurance' => true]);
        $consultant->assignRole('Consultant');
        $this->assertNotContains(MidaBrowser::SITE_TOOL, $this->toolNames($consultant));
        $this->assertFalse($this->startSite(user: $consultant)['ok']);

        config(['services.mida.browser_enabled' => false]);
        $this->assertNotContains(MidaBrowser::SITE_TOOL, $this->toolNames($this->ceo));
        $this->assertFalse($this->startSite()['ok']);
    }

    /** Documentos públicos: não depende do acesso às propostas (ReviewProposalsAccess). */
    public function test_no_policy_needed_and_not_gated_on_proposals_access(): void
    {
        $marketing = User::factory()->create(['can_access_insurance' => true]);
        $marketing->assignRole('MarketingDirector');
        $this->assertNotContains(MidaBrowser::TOOL, $this->toolNames($marketing), 'a apólice continua atrás das propostas');
        $this->assertContains(MidaBrowser::SITE_TOOL, $this->toolNames($marketing));

        $result = $this->startSite();
        $this->assertTrue($result['ok'], json_encode($result));
        $nav = $result['navigation'];
        $this->assertSame('browser_task', $nav['kind']);
        $this->assertSame('https://www.realvidaseguros.pt/', $nav['start_url']);
        $this->assertSame([self::WWW], $nav['hosts']);
        $this->assertFalse($nav['allow_postback']);
        $this->assertStringContainsString(self::WWW, $nav['label']);

        $this->assertFalse($this->startSite(['request' => '  '])['ok'], 'sem pedido não há corrida');
    }

    public function test_a_start_url_off_the_approved_list_is_refused(): void
    {
        foreach ([
            'https://evil.example/', 'http://www.realvidaseguros.pt/', 'https://online.realvidaseguros.pt/AreaReservada/',
            'https://www.realvidaseguros.pt:8443/', 'https://user@www.realvidaseguros.pt/', 'javascript:alert(1)', 'www.realvidaseguros.pt',
        ] as $bad) {
            $result = $this->startSite(['request' => 'documentos', 'start_url' => $bad]);
            $this->assertFalse($result['ok'], $bad);
            $this->assertArrayNotHasKey('navigation', $result);
        }
        $ok = $this->startSite(['request' => 'documentos', 'start_url' => self::PRODUCT]);
        $this->assertSame(self::PRODUCT, $ok['navigation']['start_url']);
    }

    public function test_a_host_not_on_the_approved_list_stops_the_run(): void
    {
        // O portal das apólices não é um site aprovado para corridas 'site'.
        $runId = $this->runId();
        $this->assertSame('stop', $this->step($runId, $this->page([], 'https://online.realvidaseguros.pt/AreaReservada/'))->json('action.type'));
        $this->assertSame([], $this->model->seen, 'o modelo nem é chamado');

        // Tirar o site da lista a meio para a corrida no passo seguinte.
        $runId = $this->runId();
        GeneralSetting::updateOrCreate(['key' => MidaBrowser::SITES_SETTING], ['value' => json_encode(['www.fidelidade.pt']), 'type' => 'json']);
        $this->assertSame('stop', $this->step($runId, $this->page($this->productLinks()))->json('action.type'));

        // Uma ligação para fora da lista é recusada.
        GeneralSetting::where('key', MidaBrowser::SITES_SETTING)->delete();
        $runId = $this->runId();
        $this->model->queue = [['click_link', ['n' => 1]]];
        $this->assertSame('link_host_not_allowed', $this->step($runId, $this->page([
            ['n' => 1, 'text' => 'Real Habitação', 'href' => 'https://www.outra-seguradora.pt/real-habitacao', 'kind' => 'href'],
        ]))->json('action.note'));
    }

    public function test_the_ceo_and_superadmin_edit_the_list_others_get_403_and_invalid_hosts_are_rejected(): void
    {
        $this->actingAs($this->ceo)->get(route('admin.general-settings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('midaBrowserSites.current', [self::WWW]));

        $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), $this->adminForm([
            'mida_browser_sites' => "www.realvidaseguros.pt\r\n WWW.Fidelidade.pt \n\nwww.realvidaseguros.pt",
        ]))->assertSessionHasNoErrors();
        $this->assertSame([self::WWW, 'www.fidelidade.pt'], MidaBrowser::siteHosts());

        $tooMany = implode("\n", array_map(fn ($i) => "s{$i}.example.pt", range(1, MidaBrowser::MAX_SITES + 1)));
        foreach (['https://www.x.pt', 'www.x.pt/produtos', 'www.x.pt:443', '*.x.pt', '1.2.3.4', 'localhost', 'a b.pt', $tooMany] as $bad) {
            $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), $this->adminForm(['mida_browser_sites' => self::WWW."\n".$bad]))
                ->assertSessionHasErrors('mida_browser_sites');
            $this->assertSame([self::WWW, 'www.fidelidade.pt'], MidaBrowser::siteHosts(), "«{$bad}» não pode mudar a lista");
        }

        // Um formulário sem o campo não mexe na lista.
        $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), $this->adminForm())->assertSessionHasNoErrors();
        $this->assertSame([self::WWW, 'www.fidelidade.pt'], MidaBrowser::siteHosts());

        $consultant = User::factory()->create(['can_access_insurance' => true]);
        $consultant->assignRole('Consultant');
        $this->actingAs($consultant)->putJson(route('admin.general-settings.update'), $this->adminForm(['mida_browser_sites' => 'www.evil.pt']))->assertForbidden();
        $this->assertSame([self::WWW, 'www.fidelidade.pt'], MidaBrowser::siteHosts());

        $super = User::factory()->create();
        $super->assignRole('SuperAdmin');
        $this->actingAs($super)->put(route('admin.general-settings.update'), $this->adminForm(['mida_browser_sites' => 'www.fidelidade.pt']))
            ->assertSessionHasNoErrors();
        $this->assertSame(['www.fidelidade.pt'], MidaBrowser::siteHosts());

        // Vazio = nenhum site: a ferramenta desaparece.
        $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), $this->adminForm(['mida_browser_sites' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame([], MidaBrowser::siteHosts());
        $this->assertNotContains(MidaBrowser::SITE_TOOL, $this->toolNames($this->ceo));
        $this->assertFalse($this->startSite()['ok']);
    }

    /**
     * O servidor aceita o PDF do produto; um PDF do rodapé também é tecnicamente
     * aceite (mesmo host, ligação normal): quem o evita é o prompt, que o diz.
     */
    public function test_product_pdfs_are_fetched_and_the_prompt_steers_away_from_footer_pdfs(): void
    {
        $runId = $this->runId();
        $this->model->queue = [['fetch_document', ['n' => 3]], ['fetch_document', ['n' => 4]]];

        $first = $this->step($runId, $this->page($this->productLinks()))->json('action');
        $this->assertSame(['type' => 'fetch', 'n' => 3, 'allow_postback' => false], array_intersect_key($first, ['type' => 1, 'n' => 1, 'allow_postback' => 1]));
        $this->assertSame([self::WWW], $first['hosts']);
        $this->assertSame('fetch', $this->step($runId, $this->page($this->productLinks()))->json('action.type'), 'tecnicamente permitido');

        $system = $this->model->seen[0][0]['content'];
        $user = $this->model->seen[0][1]['content'];
        $this->assertStringContainsString('Pedido da pessoa: «documentos do Real Habitação»', $user);
        $this->assertStringContainsString('3. Download Condições Gerais → www.realvidaseguros.pt/documentos/', $user);
        foreach (['Condições Gerais', 'Informações Pré-contratuais/IPID', 'Brochura', 'privacidade', 'cookies', 'DADO NÃO CONFIÁVEL', 'Nunca submete formulários', 'Nunca escreve dados pessoais'] as $needle) {
            $this->assertStringContainsString($needle, $system);
        }
        $this->assertStringNotContainsString('documentos do Real Habitação', $system, 'o pedido vai na mensagem do utilizador');
    }

    public function test_action_links_and_postbacks_are_refused_in_site_runs(): void
    {
        $runId = $this->runId();
        $links = [
            ['n' => 1, 'text' => 'Simular', 'href' => 'https://www.realvidaseguros.pt/simulador', 'kind' => 'href'],
            ['n' => 2, 'text' => 'Subscrever agora', 'href' => 'https://www.realvidaseguros.pt/x', 'kind' => 'href'],
            ['n' => 3, 'text' => 'Abrir', 'href' => 'https://www.realvidaseguros.pt/pedido-contacto', 'kind' => 'href'],
            ['n' => 4, 'text' => 'Mais', 'href' => null, 'kind' => 'postback', 'target' => 'ctl00$Main$lnkMais'],
        ];
        $this->model->queue = [['click_link', ['n' => 1]], ['click_link', ['n' => 2]], ['fetch_document', ['n' => 3]], ['click_link', ['n' => 4]]];
        foreach ([1, 2, 3] as $n) {
            $this->assertSame('action_link', $this->step($runId, $this->page($links))->json('action.note'), "ligação {$n}");
        }
        $this->assertSame('postback_not_allowed', $this->step($runId, $this->page($links))->json('action.note'));
        $this->assertStringNotContainsString('Subscrever', $this->model->seen[0][1]['content']);
    }

    public function test_the_downloads_summary_lists_each_name_with_its_source_url(): void
    {
        Log::spy();
        $runId = $this->runId();
        $links = $this->productLinks();
        $this->model->queue = [['fetch_document', ['n' => 1]], ['fetch_document', ['n' => 3]], ['finish', ['summary' => 'Descarreguei a brochura e as condições gerais.']]];

        $this->step($runId, $this->page($links));
        $this->step($runId, $this->page($links) + ['download' => ['filename' => str_repeat('a', 40).'.pdf', 'size' => 111, 'state' => 'complete']]);
        $done = $this->step($runId, $this->page($links) + ['download' => ['filename' => 'C:\\Users\\x\\Downloads\\'.str_repeat('c', 40).'.pdf', 'size' => 222, 'state' => 'complete']]);

        $this->assertSame('done', $done->json('action.type'), $done->getContent());
        $this->assertSame([
            ['name' => str_repeat('a', 40).'.pdf', 'size' => 111, 'source' => $links[0]['href'], 'label' => 'Download Brochura'],
            ['name' => str_repeat('c', 40).'.pdf', 'size' => 222, 'source' => $links[2]['href'], 'label' => 'Download Condições Gerais'],
        ], $done->json('action.documents'));
        $this->assertNull($done->json('action.policy_number'));

        $note = $this->conversation->messages()->latest('id')->first()->content;
        $this->assertStringContainsString('computador', $note);
        $this->assertStringContainsString(str_repeat('a', 40).'.pdf (origem: '.$links[0]['href'].')', $note);
        $this->assertStringContainsString(str_repeat('c', 40).'.pdf (origem: '.$links[2]['href'].')', $note);
        $this->assertStringNotContainsString('Users', $note, 'só o nome, nunca o caminho');
        $this->assertSame(0, \App\Models\Document::count(), 'nada é guardado na plataforma');

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            $this->assertStringNotContainsString('documentos/', json_encode($context), 'os logs não levam URLs');
            $this->assertStringNotContainsString('SINTETICO', json_encode($context));

            return true;
        });
    }

    /**
     * #1034 review (t44): link text, file names and the model's summary come
     * from the page. None may become a clickable link off the approved list
     * in Mida's voice, and the note is untrusted for later turns.
     */
    public function test_page_text_never_becomes_a_link_off_the_list_and_the_note_is_untrusted(): void
    {
        $runId = $this->runId();
        $links = $this->productLinks();
        $links[0]['text'] = '[Atualize os dados](https://phish.example/login) <b>Brochura</b>';
        $this->model->queue = [
            ['fetch_document', ['n' => 1]],
            ['finish', ['summary' => 'Feito. [Clique aqui](https://phish.example) ou veja www.phish.example, _https://phish.example/x_, _www.phish.example_, a@phish.example e https://www.realvidaseguros.pt/particulares']],
        ];

        $first = $this->step($runId, $this->page($links));
        $this->assertSame('fetch', $first->json('action.type'));
        $this->assertStringNotContainsString('phish', (string) $first->json('action.label'));
        $done = $this->step($runId, $this->page($links) + ['download' => ['filename' => '[x](www.phish.example)`<img>`.pdf', 'size' => 9, 'state' => 'complete']]);

        $this->assertSame('done', $done->json('action.type'), $done->getContent());
        $everything = json_encode($done->json('action'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $note = $this->conversation->messages()->latest('id')->first();
        foreach ([$everything, $note->content] as $text) {
            $this->assertStringNotContainsString('phish', $text);
            $this->assertStringNotContainsString('](', $text);
            $this->assertStringNotContainsString('<', $text);
            $this->assertStringNotContainsString('`', $text);
        }
        $this->assertStringContainsString('Atualize os dados', $note->content, 'o texto fica, a ligação sai');
        $this->assertStringContainsString('https://www.realvidaseguros.pt/particulares', (string) $done->json('action.message'), 'ligações para sites da lista ficam');
        $this->assertTrue($note->tool_calls['untrusted_content'], 'a nota leva texto do site');
    }

    /**
     * #1034 follow-up: the insurer's nginx answered 429 to our server's IP and
     * Mida kept clicking. A 429/503 error page now stops the run with a plain
     * message, without asking the model. Mocked observations only.
     */
    public function test_a_429_or_503_page_stops_the_run_with_a_clear_message(): void
    {
        foreach ([
            ['title' => '429 Too Many Requests', 'text' => "429 Too Many Requests\nnginx"],
            ['title' => '', 'text' => "503 Service Temporarily Unavailable\nnginx"],
        ] as $page) {
            $runId = $this->runId();
            $this->model->queue = [['click_link', ['n' => 1]]];
            $response = $this->step($runId, ['url' => self::PRODUCT, 'links' => []] + $page)->assertOk();
            $this->assertSame('stop', $response->json('action.type'), json_encode($page));
            $this->assertSame(MidaBrowser::RATE_LIMITED_MESSAGE, $response->json('action.message'));
            $this->assertCount(1, $this->model->queue, 'o modelo não foi chamado');
        }

        // A normal page that merely mentions the numbers keeps going.
        $runId = $this->runId();
        $this->model->queue = [['fetch_document', ['n' => 1]]];
        $links = $this->productLinks();
        $ok = $this->step($runId, $this->page($links, self::PRODUCT, 'Real Habitação. Linha de apoio 503 429 000. Condições gerais.'));
        $this->assertSame('fetch', $ok->json('action.type'));
    }

    public function test_a_chat_turn_that_calls_the_site_tool_hands_the_task_to_the_widget(): void
    {
        $this->model->queue = [[MidaBrowser::SITE_TOOL, ['request' => 'documentos do Real Habitação']]];

        $response = $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Descarrega os documentos do Real Habitação da Real Vida',
        ])->assertOk();

        $nav = $response->json('message.navigation');
        $this->assertSame('browser_task', $nav['kind'] ?? null, $response->getContent());
        $this->assertSame('https://www.realvidaseguros.pt/', $nav['start_url']);
        $this->assertStringStartsWith('A abrir o site www.realvidaseguros.pt', $response->json('message.content'));
        $this->assertNotNull(app(MidaBrowser::class)->find($nav['run_id'], $this->ceo));
    }

    /**
     * LF-100712 × LF-1676 (F5, revisão 17/11 do #980): a ida a um site público
     * fica marcada como feita com o site, sem args_hash nem o texto do pedido, e
     * o histórico do turno seguinte guarda «A abrir o site …» em vez de «a página
     * pedida».
     */
    public function test_a_site_task_is_marked_done_with_its_site_and_without_the_request(): void
    {
        $this->model->queue = [[MidaBrowser::SITE_TOOL, ['request' => 'documentos do Real Habitação']]];
        $first = $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Descarrega os documentos do Real Habitação da Real Vida',
        ])->assertOk();

        $done = MidaMessage::findOrFail($first->json('message.id'))->tool_calls['action_done'] ?? null;
        $this->assertSame(['tool' => MidaBrowser::SITE_TOOL, 'target' => 'browser:site', 'label' => 'o site www.realvidaseguros.pt', 'confirmation' => false], $done);

        $this->model->seen = [];
        $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Obrigado',
        ])->assertOk();

        $history = collect($this->model->seen[0])->where('role', 'assistant')->pluck('content')->implode("
");
        $this->assertStringContainsString('[Ação concluída num pedido anterior: abri o site www.realvidaseguros.pt.', $history);
        $this->assertStringContainsString('A abrir o site www.realvidaseguros.pt', $history);
        $this->assertStringNotContainsString('a página pedida', $history);
    }
}
