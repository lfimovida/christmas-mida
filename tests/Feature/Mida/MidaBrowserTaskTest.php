<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Mida\Browser\MidaBrowser;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1676 fase 1 (demo 12/11) — a Mida conduz o separador da Real Vida no
 * Chrome da pessoa. Atrás de MIDA_BROWSER_ENABLED; só ligações (incl.
 * __doPostBack, André 11/11 R1 a), downloads para o computador da pessoa
 * (R3/R4 a: nada anexado, nenhum ficheiro no servidor), logs sem texto.
 */
class MidaBrowserTaskTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private Policy $policy;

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
            'services.mida.browser_roles' => 'CEO,AdministrativeCoordinator',
            'services.mida.browser_max_steps' => 25,
        ]);
        foreach (['CEO', 'Consultant', 'AdministrativeCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');

        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $type = InsuranceType::forceCreate(['business_sector_id' => $sector->id, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH']);
        $status = PolicyStatus::forceCreate(['name' => 'Ativa']);
        $this->policy = Policy::create([
            'number' => '07/428001', 'start_date' => '2026-03-01', 'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => '123456789', 'insurance_type_id' => $type->id, 'policy_status_id' => $status->id, 'user_id' => $this->ceo->id,
        ]);
        $this->conversation = MidaConversation::create(['user_id' => $this->ceo->id, 'title' => 'Teste']);

        // O modelo dos passos: devolve a próxima ação da fila e guarda o que recebeu.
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

    private function startRun(?User $user = null): array
    {
        $registry = app(MidaToolRegistry::class);
        $registry->forConversation($this->conversation->id);

        return $registry->execute(MidaBrowser::TOOL, ['policy_id' => $this->policy->id], $user ?? $this->ceo);
    }

    private function page(array $links, string $url = 'https://online.realvidaseguros.pt/AreaReservada/Apolices.aspx', string $text = 'Lista de apólices SINTETICO-PAGINA'): array
    {
        return ['url' => $url, 'title' => 'Apólices', 'text' => $text, 'links' => $links];
    }

    private function step(string $runId, array $observation, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ceo)->postJson("/web-api/mida/browser-runs/{$runId}/step", ['observation' => $observation]);
    }

    private function toolNames(User $user): array
    {
        return array_map(fn ($d) => $d['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($user));
    }

    public function test_flag_off_hides_the_tool_and_the_routes(): void
    {
        $result = $this->startRun();
        $runId = $result['navigation']['run_id'];
        config(['services.mida.browser_enabled' => false]);

        $this->assertNotContains(MidaBrowser::TOOL, $this->toolNames($this->ceo));
        $this->step($runId, $this->page([]))->assertNotFound();
        $this->actingAs($this->ceo)->postJson("/web-api/mida/browser-runs/{$runId}/stop")->assertNotFound();
        $this->assertFalse(app(MidaToolRegistry::class)->execute(MidaBrowser::TOOL, ['policy_id' => $this->policy->id], $this->ceo)['ok']);
    }

    public function test_only_listed_roles_with_insurance_access_get_the_tool(): void
    {
        $this->assertContains(MidaBrowser::TOOL, $this->toolNames($this->ceo));

        $consultant = User::factory()->create(['can_access_insurance' => true]);
        $consultant->assignRole('Consultant');
        $this->assertNotContains(MidaBrowser::TOOL, $this->toolNames($consultant));

        $creditOnly = User::factory()->create(['can_access_insurance' => false]);
        $creditOnly->assignRole('CEO');
        $this->assertNotContains(MidaBrowser::TOOL, $this->toolNames($creditOnly));
    }

    public function test_the_tool_returns_a_client_action_for_a_visible_policy_only(): void
    {
        $result = $this->startRun();
        $this->assertTrue($result['ok']);
        $nav = $result['navigation'];
        $this->assertSame('browser_task', $nav['kind']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $nav['run_id']);
        $this->assertSame(['online.realvidaseguros.pt'], $nav['hosts']);
        $this->assertTrue($nav['allow_postback']);
        $this->assertStringContainsString('07/428001', $nav['label']);

        $registry = app(MidaToolRegistry::class);
        $registry->forConversation($this->conversation->id);
        $this->assertFalse($registry->execute(MidaBrowser::TOOL, ['policy_id' => 999999], $this->ceo)['ok']);
    }

    public function test_a_run_belongs_to_its_owner(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $other = User::factory()->create(['can_access_insurance' => true]);
        $other->assignRole('CEO');

        $this->step($runId, $this->page([]), $other)->assertNotFound();
        $this->step(str_repeat('a', 32), $this->page([]))->assertNotFound();
    }

    public function test_the_model_picks_a_listed_link_and_the_page_is_marked_untrusted(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $this->model->queue = [['click_link', ['n' => 2]]];

        $response = $this->step($runId, $this->page([
            ['n' => 1, 'text' => 'Simulações', 'href' => 'https://online.realvidaseguros.pt/AreaReservada/Sim.aspx', 'kind' => 'href'],
            ['n' => 2, 'text' => 'Apólice 07/428001', 'href' => null, 'kind' => 'postback'],
        ]))->assertOk();

        $this->assertSame('click', $response->json('action.type'));
        $this->assertSame(2, $response->json('action.n'));
        $this->assertTrue($response->json('action.allow_postback'));
        $prompt = json_encode($this->model->seen[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('07/428001', $prompt);
        $this->assertStringContainsString('DADO NÃO CONFIÁVEL', $prompt);
        // LF-100715: search terms in a listed field, never a submit nor a password.
        $this->assertStringContainsString('Nunca submete formulários nem carrega em botões', $prompt);
        $this->assertStringContainsString('Nunca escreve palavras-passe', $prompt);
    }

    /** LF-100715 — the policy portal is the insurer's own, with the person's session: a policy number is the search. */
    public function test_on_the_policy_portal_mida_may_type_the_policy_number_into_a_listed_field(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $this->model->queue = [['type_text', ['f' => 1, 'text' => '07/428001']]];
        $page = $this->page([]) + ['fields' => [['f' => 1, 'label' => 'N.º de apólice', 'type' => 'text']]];

        $action = $this->step($runId, $page)->assertOk()->json('action');

        $this->assertSame('type', $action['type']);
        $this->assertSame('07/428001', $action['text']);
        $this->assertSame(['online.realvidaseguros.pt'], $action['hosts']);
    }

    public function test_unknown_links_off_list_links_and_disallowed_postbacks_are_refused(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $links = [
            ['n' => 1, 'text' => 'Fora', 'href' => 'https://evil.example/x', 'kind' => 'href'],
            ['n' => 2, 'text' => 'Postback', 'href' => null, 'kind' => 'postback'],
        ];
        $this->model->queue = [['click_link', ['n' => 99]], ['click_link', ['n' => 1]], ['fetch_document', ['n' => 1]]];
        $this->assertSame('unknown_link', $this->step($runId, $this->page($links))->json('action.note'));
        $this->assertSame('link_host_not_allowed', $this->step($runId, $this->page($links))->json('action.note'));
        $this->assertSame('link_host_not_allowed', $this->step($runId, $this->page($links))->json('action.note'));

        config(['services.mida.browser_allow_postback' => false]);
        $this->model->queue = [['click_link', ['n' => 2]]];
        $this->assertSame('postback_not_allowed', $this->step($runId, $this->page($links))->json('action.note'));
    }

    /**
     * #1026 revisão t44 (MED) — «só ligações» não é «só leitura»: uma ligação
     * que pareça uma ação (pelo texto, pelo URL ou pelo controlo do postback)
     * não chega ao modelo e é recusada se ele a escolher. «Ver apólice» e
     * «Documentos» passam.
     */
    public function test_links_that_look_like_actions_are_hidden_and_refused(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $links = [
            ['n' => 1, 'text' => 'Ver apólice', 'href' => null, 'kind' => 'postback', 'target' => 'ctl00$Main$grid$ctl02$lnkVer'],
            ['n' => 2, 'text' => 'Documentos', 'href' => 'https://online.realvidaseguros.pt/AreaReservada/Docs.aspx?id=7', 'kind' => 'href'],
            ['n' => 3, 'text' => 'ANULAÇÃO da apólice', 'href' => null, 'kind' => 'postback', 'target' => 'ctl00$Main$lnk3'],
            ['n' => 4, 'text' => 'Clique aqui', 'href' => null, 'kind' => 'postback', 'target' => 'ctl00$Main$grid$lnkEliminarApolice'],
            ['n' => 5, 'text' => 'Abrir', 'href' => 'https://online.realvidaseguros.pt/AreaReservada/ConfirmarPagamento.aspx', 'kind' => 'href'],
            ['n' => 6, 'text' => 'Enviar proposta', 'href' => null, 'kind' => 'postback', 'target' => 'x'],
        ];
        $this->model->queue = [['click_link', ['n' => 3]], ['click_link', ['n' => 4]], ['fetch_document', ['n' => 5]], ['click_link', ['n' => 6]], ['click_link', ['n' => 1]], ['fetch_document', ['n' => 2]]];

        foreach ([3, 4, 5, 6] as $n) {
            $this->assertSame('action_link', $this->step($runId, $this->page($links))->json('action.note'), "ligação {$n}");
        }
        $this->assertSame(['type' => 'click', 'n' => 1], array_intersect_key($this->step($runId, $this->page($links))->json('action'), ['type' => 1, 'n' => 1]));
        $this->assertSame(['type' => 'fetch', 'n' => 2], array_intersect_key($this->step($runId, $this->page($links))->json('action'), ['type' => 1, 'n' => 2]));

        $listed = $this->model->seen[0][1]['content'];
        $this->assertStringContainsString('1. Ver apólice', $listed);
        $this->assertStringContainsString('2. Documentos', $listed);
        foreach (['ANULAÇÃO', 'Clique aqui', 'Abrir', 'Enviar proposta'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $listed, 'o modelo nem vê a ligação');
        }
        foreach (['Anular', 'eliminar', 'CANCELAR', 'Confirmar', 'Aceitar', 'Alterar', 'Resgatar', 'Assinar', 'Apagar', 'Remover', 'Gravar', 'Guardar', 'Submeter', 'Pagar'] as $word) {
            $this->assertTrue(MidaBrowser::looksLikeAction($word), $word);
        }
        foreach (['Ver apólice', 'Documentos', 'Condições Particulares', 'Recibos', 'Apólices', 'Seguinte'] as $ok) {
            $this->assertFalse(MidaBrowser::looksLikeAction($ok), $ok);
        }
    }

    /**
     * t44's probe of 2bc55137b: English .NET ids, more pt verbs and camelCase
     * paths got through. The href is split like the postback target.
     */
    public function test_action_ids_in_english_and_camel_case_paths_are_refused(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $rv = 'https://online.realvidaseguros.pt';
        $probes = [
            ['target' => 'ctl00$Main$btnSubmit'], ['target' => 'ctl00$Main$lnkSave'], ['target' => 'ctl00$Main$lnkUpdate'],
            ['target' => 'ctl00$Main$lnkSend'], ['target' => 'ctl00$Main$lnkPay'], ['target' => 'ctl00$Main$lnkApprove'],
            ['target' => 'ctl00$Main$lnkAccept'], ['target' => 'ctl00$Main$lnkReject'], ['target' => 'ctl00$Main$lnkExcluir'],
            ['target' => 'ctl00$Main$lnkConcluir'], ['target' => 'ctl00$Main$lnkFinalizar'],
            ['href' => $rv.'/Apolice/DoCancel.aspx'], ['href' => $rv.'/ApoliceAnular.aspx'], ['href' => $rv.'/Recibos/payNow.aspx'],
            ['text' => 'Pedir 2.ª via'], ['text' => 'Solicitar alteração'], ['text' => 'Novo pedido'], ['target' => 'ctl00$Main$lnkInsert'], ['href' => $rv.'/Apolice/SolicitarSegundaVia.aspx'],
        ];
        $this->model->queue = array_fill(0, count($probes) + 1, ['click_link', ['n' => 1]]);
        foreach ($probes as $probe) {
            $link = isset($probe['text'])
                ? ['n' => 1, 'text' => $probe['text'], 'href' => null, 'kind' => 'postback', 'target' => 'ctl00$Main$lnk1']
                : (isset($probe['target'])
                ? ['n' => 1, 'text' => 'Ver', 'href' => null, 'kind' => 'postback', 'target' => $probe['target']]
                : ['n' => 1, 'text' => 'Ver', 'href' => $probe['href'], 'kind' => 'href']);
            $this->assertSame('action_link', $this->step($runId, $this->page([$link]))->json('action.note'), json_encode($probe));
        }
        // Still allowed: ordinary document pages and ids.
        $ok = ['n' => 1, 'text' => 'Ver', 'href' => $rv.'/AreaReservada/ApoliceDetalhe.aspx?id=7', 'kind' => 'href'];
        $this->assertSame('click', $this->step($runId, $this->page([$ok]))->json('action.type'));
        foreach (['ctl00$Main$grid$ctl02$lnkVer', 'ctl00$Main$lnkDocumentos', 'ctl00$Main$lnkRecibos'] as $id) {
            $this->assertFalse(MidaBrowser::looksLikeAction(preg_replace('/(?<=[a-z])(?=[A-Z])|[$_.:\/-]+/', ' ', $id)), $id);
        }
    }

    public function test_leaving_the_allowed_hosts_stops_the_run(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $response = $this->step($runId, $this->page([], 'https://evil.example/login'))->assertOk();
        $this->assertSame('stop', $response->json('action.type'));
        $this->assertSame([], $this->model->seen, 'o modelo nem é chamado');
        $this->assertSame('done', $this->step($runId, $this->page([]))->json('action.type'), 'a corrida parada não continua');
    }

    public function test_downloads_stay_on_the_persons_computer_and_only_names_are_kept(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $doc = ['n' => 3, 'text' => 'Condições Particulares', 'href' => 'https://online.realvidaseguros.pt/Docs/CP.aspx?id=1', 'kind' => 'href'];
        $this->model->queue = [['fetch_document', ['n' => 3]], ['finish', ['summary' => 'Descarreguei as condições particulares.']]];

        $this->assertSame('fetch', $this->step($runId, $this->page([$doc]))->json('action.type'));
        $done = $this->step($runId, $this->page([$doc]) + ['download' => ['filename' => 'CondicoesParticulares_07-428001.pdf', 'size' => 12345, 'state' => 'complete']]);

        $this->assertSame('done', $done->json('action.type'), $done->getContent());
        $this->assertSame([['name' => 'CondicoesParticulares_07-428001.pdf', 'size' => 12345]], $done->json('action.documents'));
        $note = $this->conversation->messages()->latest('id')->first();
        $this->assertStringContainsString('CondicoesParticulares_07-428001.pdf', $note->content);
        $this->assertStringContainsString('computador', $note->content);
        $this->assertSame(0, \App\Models\Document::count(), 'nada é anexado na plataforma');
    }

    public function test_stopped_by_the_person_and_the_step_limit_end_the_run(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $this->assertSame('stop', $this->step($runId, ['error' => 'stopped_by_user'])->json('action.type'));

        config(['services.mida.browser_max_steps' => 2]);
        $runId = $this->startRun()['navigation']['run_id'];
        $this->model->queue = [['click_link', ['n' => 1]], ['click_link', ['n' => 1]], ['click_link', ['n' => 1]]];
        $link = [['n' => 1, 'text' => 'Seguinte', 'href' => 'https://online.realvidaseguros.pt/a.aspx', 'kind' => 'href']];
        $this->step($runId, $this->page($link));
        $this->step($runId, $this->page($link));
        $this->assertSame('done', $this->step($runId, $this->page($link))->json('action.type'));
    }

    /** LF-100714 — the extension's own refusals end the run with their own sentence, and nothing more is asked of the model. */
    public function test_a_pause_by_the_person_and_the_extension_limit_end_the_run(): void
    {
        $runId = $this->startRun()['navigation']['run_id'];
        $paused = $this->step($runId, ['error' => 'paused_by_user']);
        $this->assertSame('stop', $paused->json('action.type'));
        $this->assertSame(MidaBrowser::PAUSED_MESSAGE, $paused->json('action.message'));
        $this->assertSame('finished', $this->step($runId, $this->page([]))->json('status'), 'the run is over');

        $runId = $this->startRun()['navigation']['run_id'];
        $limit = $this->step($runId, ['error' => 'run_limit']);
        $this->assertSame('done', $limit->json('action.type'));
        $this->assertSame(MidaBrowser::RUN_LIMIT_MESSAGE, $limit->json('action.message'));
        $this->assertSame([], $this->model->seen, 'no model call for either');
    }

    public function test_a_chat_turn_that_calls_the_tool_hands_the_browser_task_to_the_widget(): void
    {
        $this->model->queue = [[MidaBrowser::TOOL, ['policy_id' => $this->policy->id]]];

        $response = $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Vai buscar os documentos da apólice 07/428001 à Real Vida',
        ])->assertOk();

        $nav = $response->json('message.navigation');
        $this->assertSame('browser_task', $nav['kind'] ?? null, $response->getContent());
        $this->assertStringStartsWith('A abrir o portal da Real Vida', $response->json('message.content'));
        $this->assertNotNull(app(MidaBrowser::class)->find($nav['run_id'], $this->ceo));
    }

    /**
     * LF-100712 × LF-1676: a ida ao portal fica marcada como feita, sem args_hash
     * nem valores, e o histórico guarda a confirmação com a apólice (o contexto
     * do turno seguinte). Uma navegação a seguir não é recusada.
     */
    public function test_a_browser_task_is_marked_done_and_keeps_its_context_in_the_history(): void
    {
        $this->model->queue = [[MidaBrowser::TOOL, ['policy_id' => $this->policy->id]]];
        $first = $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Vai buscar os documentos da apólice 07/428001 à Real Vida',
        ])->assertOk();

        $done = MidaMessage::findOrFail($first->json('message.id'))->tool_calls['action_done'] ?? null;
        $this->assertSame(['tool' => MidaBrowser::TOOL, 'target' => 'browser:real_vida', 'label' => 'o portal da Real Vida', 'confirmation' => false], $done);

        $this->model->queue = [['navigate_platform', ['destination' => 'calendar']]];
        $second = $this->actingAs($this->ceo)->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
            'message' => 'Agora mostra-me o calendário',
        ])->assertOk();
        $this->assertNotNull($second->json('message.navigation'), 'a navegação seguinte não é recusada');

        $history = collect(end($this->model->seen))->where('role', 'assistant')->pluck('content')->implode("\n");
        $this->assertStringContainsString('[Ação concluída num pedido anterior: abri o portal da Real Vida.', $history);
        $this->assertStringContainsString('A abrir o portal da Real Vida (apólice 07/428001)', $history);
    }

    public function test_logs_carry_no_page_text_nor_link_text(): void
    {
        Log::spy();
        $runId = $this->startRun()['navigation']['run_id'];
        $this->model->queue = [['click_link', ['n' => 1]]];
        $this->step($runId, $this->page([['n' => 1, 'text' => 'SINTETICO-LIGACAO', 'href' => 'https://online.realvidaseguros.pt/a.aspx', 'kind' => 'href']]));

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            $this->assertStringNotContainsString('SINTETICO', $message.json_encode($context));

            return true;
        });
    }
}
