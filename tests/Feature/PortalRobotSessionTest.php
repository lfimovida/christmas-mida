<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\ProposalStatusHistory;
use App\Notifications\FundingPortalDocumentsClientNotification;
use App\Notifications\FundingPortalDocumentsObtainedNotification;
use App\Services\PortalRobot\PortalRobotSessionService;
use App\Services\PortalRobot\PortalRobotSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1560 (fatia 2) — «Obter automaticamente» na página do pedido de
 * documentos: a plataforma abre a sessão no serviço de sessões (pedido
 * assinado, só ids), dá à página um bilhete de uso único, e recebe de volta
 * (callbacks assinados) o estado e o resultado do robô — que entra JÁ
 * submetido, com cliente e gestora avisados documento a documento.
 *
 * O login do cliente nunca passa pela plataforma (vai da página para o
 * serviço pelo WebSocket); o que se prova aqui é que nada do que a
 * plataforma manda ou guarda tem dados do titular além de ids. A prova de
 * que o serviço não regista o que o cliente escreve está nos testes Node
 * (tools/portal-robot/test/stream.test.mjs).
 */
class PortalRobotSessionTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    private const SECRET = 'test-stream-secret-0123456789-0123456789';

    /** The holder's NIF (the fixture's client_nif); the portal account in the mock is the holder's unless a test says otherwise. */
    private const HOLDER_NIF = '245678913';

    private bool $streamDown = false;

    /** The per-tab secret the last start() returned (MED-1). */
    private ?string $tabKey = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
        $this->withoutVite();
        config([
            'portal_robot.enabled'           => true,
            'portal_robot.stream.url'        => 'http://stream.test',
            'portal_robot.stream.public_url' => 'wss://stream.test/ws',
            'portal_robot.stream.secret'     => self::SECRET,
        ]);
        Http::fake(['stream.test/*' => function () {
            if ($this->streamDown) {
                throw new ConnectionException('down');
            }

            return Http::response(['state' => 'waiting'], 201);
        }]);
    }

    // -- helpers ----------------------------------------------------------

    private function process(array $attributes = [], ?string $nif = self::HOLDER_NIF): Proposal
    {
        $proposal = $this->makeProcess(
            stage: 'Documentos requisitados',
            financingType: 'Financiamento a 100%',
            attributes: $attributes + ['docs_submitted_at' => null, 'docs_approved_at' => null],
        );
        $proposal->proposalDetails()->first()->accountHolders()->update(['nif' => $nif]);

        return $proposal;
    }

    /** The header the tab that opened the session sends. */
    private function tab(?string $key = null): array
    {
        return [PortalRobotSessionService::TAB_HEADER => $key ?? $this->tabKey];
    }

    private function holder(Proposal $proposal): AccountHolder
    {
        return $proposal->proposalDetails()->first()->accountHolders()->first();
    }

    private function start(Proposal $proposal, string $portal = 'at', array $docs = ['at_irs', 'at_domicilio'], array $consent = ['consent' => true, 'consent_version' => PortalRobotSessionService::CONSENT_VERSION])
    {
        $response = $this->postJson(route('public.docs.portal.start', ['token' => $proposal->docs_request_token]), [
            'holder_id' => $this->holder($proposal)->id,
            'portal'    => $portal,
            'docs'      => $docs,
        ] + $consent);
        if ($response->status() === 201) {
            $this->tabKey = $response->json('tab_key');
        }

        return $response;
    }

    private function serviceCallback(string $uuid, string $kind, array $payload, ?string $signature = null)
    {
        $path = "/internal/portal-robot/sessions/{$uuid}/{$kind}";
        $body = json_encode($payload);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE'                  => 'application/json',
            'HTTP_ACCEPT'                   => 'application/json',
            'HTTP_X_PORTAL_ROBOT_SIGNATURE' => $signature ?? PortalRobotSigner::sign('POST', $path, $body),
        ], $body);
    }

    private static function pdf(string $label): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$label}\n%%EOF\n";
    }

    /**
     * What the stream service posts: the robot's manifest and the PDFs in
     * base64; identity = sha256("<salt>:<NIF of the logged-in portal account>").
     */
    private static function resultPayload(array $results, ?string $portalNif = self::HOLDER_NIF): array
    {
        $rows = [];
        $files = [];
        foreach ($results as $doc => $status) {
            $row = ['doc' => $doc, 'status' => $status, 'note' => ''];
            if ($status === 'ok') {
                $bytes = self::pdf($doc);
                $row += ['file' => "{$doc}.pdf", 'sha256' => hash('sha256', $bytes), 'pages' => 1];
                $files["{$doc}.pdf"] = base64_encode($bytes);
            }
            $rows[] = $row;
        }

        $salt = str_repeat('5a', 16);
        $identity = ['salt' => $salt];
        if ($portalNif !== null) {
            $identity += ['at' => hash('sha256', "{$salt}:{$portalNif}"), 'ss' => hash('sha256', "{$salt}:{$portalNif}")];
        }

        return ['manifest' => ['schema' => 'lf1560-portal-robot/1', 'results' => $rows, 'identity' => $identity], 'files' => $files];
    }

    private function openSession(Proposal $proposal, array $docs = ['at_irs', 'at_domicilio']): PortalRobotSession
    {
        $this->start($proposal, 'at', $docs)->assertCreated();

        return PortalRobotSession::latest('id')->firstOrFail();
    }

    /** LF-1628: the service's last callback, once the session browser is destroyed. */
    private function closedCallback(PortalRobotSession $session, string $logout = 'ok', bool $entered = true, string $state = 'done', ?string $reason = null)
    {
        return $this->serviceCallback($session->uuid, 'closed', ['state' => $state, 'reason' => $reason, 'entered' => $entered, 'logout' => $logout]);
    }

    /** LF-1628: what the robot wrote to the process history (rows with no user), oldest first. */
    private function robotHistory(Proposal $proposal): array
    {
        return ProposalStatusHistory::where('proposal_id', $proposal->id)->whereNull('user_id')->orderBy('id')->pluck('description')->all();
    }

    /** The one client closure email: its data, rendered HTML and subject. */
    private function closureEmail(): array
    {
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 1);
        $got = null;
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($n, $channels, $notifiable) use (&$got) {
            $mail = $n->toMail($notifiable);
            $got = ['data' => $n->toArray($notifiable)['data'], 'html' => (string) $mail->render(), 'subject' => $mail->subject, 'to' => $notifiable->routes['mail'] ?? null];

            return true;
        });

        return $got;
    }

    // -- the page -------------------------------------------------------------

    public function test_with_the_flag_off_or_the_service_unconfigured_nothing_is_offered_and_the_routes_are_404(): void
    {
        $proposal = $this->process();
        foreach ([['portal_robot.enabled' => false], ['portal_robot.stream.secret' => 'short']] as $off) {
            config($off);
            $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
                ->assertInertia(fn (AssertableInertia $page) => $page->where('portalRobot', null));
            $this->start($proposal)->assertNotFound();
            $this->serviceCallback('00000000-0000-4000-8000-000000000000', 'streaming', [])->assertNotFound();
            config(['portal_robot.enabled' => true, 'portal_robot.stream.secret' => self::SECRET]);
        }
        Http::assertNothingSent();
    }

    public function test_the_page_offers_per_holder_and_portal_only_the_requested_empty_documents(): void
    {
        $proposal = $this->process();
        $holder = $this->holder($proposal);

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('portalRobot.offers.0.holder_id', $holder->id)
                ->where('portalRobot.offers.0.portal', 'at')
                ->where('portalRobot.offers.0.docs', fn ($docs) => collect($docs)->pluck('doc')->all() === ['at_irs', 'at_liquidacao', 'at_domicilio', 'at_nao_divida', 'at_predial_negativa'])
                ->where('portalRobot.offers.1.portal', 'ss')
                ->where('portalRobot.offers.1.docs.0.doc', 'ss_nao_divida')
                ->where('portalRobot.sessions', []));

        // a slot the client already filled is no longer offered
        $slot = \App\Models\FundingRequiredDocument::forType('Financiamento a 100%')->where('title', 'Certidão de Domicílio Fiscal – AT')->firstOrFail();
        (new Document())->forceFill(['proposal_id' => $proposal->id, 'funding_required_document_id' => $slot->id, 'account_holder_id' => $holder->id, 'name' => 'domicilio.pdf', 'path' => 'x/domicilio.pdf'])->save();
        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('portalRobot.offers.0.docs', fn ($docs) => ! in_array('at_domicilio', collect($docs)->pluck('doc')->all(), true)));

        // approved documentation: nothing to offer
        $proposal->forceFill(['docs_approved_at' => now()])->save();
        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('portalRobot', null));
    }

    // -- opening a session ----------------------------------------------------

    public function test_start_asks_the_service_with_a_signed_ids_only_request_and_gives_the_page_a_one_time_ticket(): void
    {
        $proposal = $this->process();
        $holder = $this->holder($proposal);

        $response = $this->start($proposal)->assertCreated();
        $session = PortalRobotSession::firstOrFail();
        $this->assertSame('waiting', $session->status);
        $this->assertSame(['at_irs', 'at_domicilio'], $session->documents);
        $response->assertJsonPath('session.id', $session->uuid)
            ->assertJsonPath('session.status', 'waiting')
            ->assertJsonPath('stream.url', 'wss://stream.test/ws');

        // the ticket: signed for this session, short-lived
        [$payload, $sig] = explode('.', $response->json('stream.ticket'));
        $this->assertSame(hash_hmac('sha256', "ticket.{$payload}", self::SECRET), $sig);
        $ticket = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertSame($session->uuid, $ticket['sid']);
        $this->assertLessThanOrEqual(time() + 60, $ticket['exp']);
        // MED-1: the tab secret comes back once; only its hash is kept, and the ticket names that tab
        $tabKey = $response->json('tab_key');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $tabKey);
        $this->assertSame(hash('sha256', $tabKey), $session->tab_key_hash);
        $this->assertSame(substr(hash('sha256', $tabKey), 0, 16), $ticket['tab']);
        $this->assertStringNotContainsString($tabKey, json_encode((array) \Illuminate\Support\Facades\DB::table('portal_robot_sessions')->first()));
        // LOW-7: the consent shown, versioned and timed
        $this->assertSame(PortalRobotSessionService::CONSENT_VERSION, $session->consent_version);
        $this->assertNotNull($session->consented_at);

        Http::assertSent(function (HttpRequest $request) use ($session, $holder) {
            $body = $request->body();
            $this->assertSame('http://stream.test/sessions', $request->url());
            $this->assertTrue(PortalRobotSigner::verify($request->header(PortalRobotSigner::HEADER)[0] ?? null, 'POST', '/sessions', $body));
            // MED-2: the holder goes as HMAC(secret, NIF), never the NIF
            $this->assertSame(['sid' => $session->uuid, 'nif_hmac' => hash_hmac('sha256', self::HOLDER_NIF, self::SECRET), 'portal' => 'at', 'docs' => ['at_irs', 'at_domicilio'], 'allow_issue' => true], json_decode($body, true));
            // nothing about the holder leaves the platform
            foreach ([$holder->name, $holder->email, '245678913'] as $personal) {
                $this->assertStringNotContainsString($personal, $body);
            }

            return true;
        });
    }

    public function test_start_refuses_documents_not_on_offer_a_second_session_and_reports_a_service_that_is_down(): void
    {
        $proposal = $this->process();
        $this->start($proposal, 'at', ['ss_nao_divida'])->assertStatus(422);
        $this->start($proposal, 'at', ['bdp_mapa'])->assertStatus(422);

        $this->start($proposal)->assertCreated();
        $this->start($proposal, 'ss', ['ss_nao_divida'])->assertStatus(422)
            ->assertJsonPath('message', 'Já há uma ligação a um portal aberta para este processo. Termina-a antes de abrir outra.');

        $other = $this->process();
        $this->streamDown = true;
        $this->start($other)->assertStatus(422)->assertJsonPath('message', 'O serviço de ligação aos portais não está disponível agora.');
        $this->assertSame('failed', PortalRobotSession::where('proposal_id', $other->id)->value('status'));
        $this->assertSame('service_unavailable', PortalRobotSession::where('proposal_id', $other->id)->value('reason'));
    }

    public function test_the_daily_limit_and_another_process_link_cannot_read_the_session(): void
    {
        config(['portal_robot.stream.daily_limit' => 1]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab())->assertOk()
            ->assertJsonPath('session.status', 'cancelled');
        $this->start($proposal)->assertStatus(422);

        $other = $this->process();
        $this->getJson(route('public.docs.portal.show', ['token' => $other->docs_request_token, 'uuid' => $session->uuid]), $this->tab())->assertNotFound();
    }

    // -- callbacks --------------------------------------------------------------

    public function test_callbacks_without_a_valid_signature_are_refused(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $path = "/internal/portal-robot/sessions/{$session->uuid}/streaming";

        $this->serviceCallback($session->uuid, 'streaming', [], 'garbage')->assertStatus(401);
        $this->serviceCallback($session->uuid, 'streaming', [], PortalRobotSigner::sign('POST', '/other/path', '[]'))->assertStatus(401);
        $this->serviceCallback($session->uuid, 'streaming', [], PortalRobotSigner::sign('POST', $path, '[]', time() - 301))->assertStatus(401);
        $this->serviceCallback($session->uuid, 'streaming', ['x' => 1], PortalRobotSigner::sign('POST', $path, '[]'))->assertStatus(401);
        $this->assertSame('waiting', $session->fresh()->status);

        $this->serviceCallback($session->uuid, 'streaming', [])->assertOk();
        $this->assertSame('streaming', $session->fresh()->status);
    }

    public function test_the_robots_result_is_filed_already_submitted_and_client_and_manager_are_told_per_document(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $session = $this->openSession($proposal);

        $this->serviceCallback($session->uuid, 'streaming', [])->assertOk();
        $this->serviceCallback($session->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->assertSame('collecting', $session->fresh()->status);

        $payload = self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'not_available', 'at_caderneta' => 'ok']);
        $this->serviceCallback($session->uuid, 'result', $payload)->assertOk();

        $session->refresh();
        $this->assertSame('done', $session->status);
        $run = PortalRobotRun::findOrFail($session->portal_robot_run_id);
        $this->assertSame('session', $run->source);
        // at_caderneta was not part of this session: dropped, never filed
        $this->assertSame(['at_irs', 'at_domicilio'], array_column($run->documents, 'doc'));

        $docs = Document::where('proposal_id', $proposal->id)->where('origin', 'portal')->get();
        $this->assertCount(1, $docs);
        $this->assertNotNull($docs[0]->submitted_at, 'filed already submitted, not «por submeter»');
        $this->assertSame($holder->id, $docs[0]->account_holder_id);
        // only the file: the stage and the client's own submission do not move
        $proposal->refresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNull($proposal->docs_submitted_at);
        // the temporary folder is gone
        $this->assertDirectoryDoesNotExist(storage_path('app/private/portal-robot-tmp/' . $session->uuid));

        // LF-1628: the client email waits for the service's `closed` (it confirms the access was closed)
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);
        $this->closedCallback($session)->assertOk();
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($n, $channels, $notifiable) use ($holder) {
            $this->assertSame($holder->email, $notifiable->routes['mail']);
            $data = $n->toArray($notifiable)['data'];
            $this->assertSame(['Comprovativo de entrega do IRS'], $data['obtained_documents']);
            $this->assertSame(['Certidão de domicílio fiscal — não está disponível no portal'], $data['failed_documents']);
            $this->assertSame('partial', $data['outcome']);
            $html = (string) $n->toMail($notifiable)->render();
            $this->assertStringContainsString('solicitamos que carregue na página do pedido de documentos', $html);
            $this->assertStringContainsString('/docs/', $html);

            return true;
        });
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) {
            $data = $n->toArray($this->creditManager)['data'];
            $this->assertTrue($data['auto_submitted']);
            $this->assertStringContainsString('Já estão submetidos', (string) $n->toMail($this->creditManager)->render());

            return true;
        });

        // the page's status, document by document
        $this->getJson(route('public.docs.portal.show', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), $this->tab())
            ->assertOk()
            ->assertJsonPath('session.status', 'done')
            ->assertJsonPath('session.documents.0.state', 'filed')
            ->assertJsonPath('session.documents.1.state', 'failed')
            ->assertJsonPath('session.documents.1.note', 'não está disponível no portal');

        // a replayed result is refused and files nothing twice
        $this->serviceCallback($session->uuid, 'result', $payload)->assertStatus(409);
        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->where('origin', 'portal')->count());
        $this->assertSame(1, PortalRobotRun::count());
    }

    public function test_closed_callback_only_includes_the_docs_link_for_the_link_addressee(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $first = $this->holder($proposal);
        $second = $first->replicate();
        $second->forceFill([
            'name' => 'Segundo Titular',
            'email' => 'segundo.titular@example.test',
            'nif' => '123456789',
            'first_holder' => false,
        ])->save();
        foreach ($proposal->proposalRgpdConsents()->where('account_holder_id', $first->id)->get() as $consent) {
            $copy = $consent->replicate();
            $copy->forceFill(['account_holder_id' => $second->id, 'client_name' => $second->name,
                'client_email' => $second->email, 'client_nif' => $second->nif,
                'token' => bin2hex(random_bytes(32))])->save();
        }

        $firstSession = $this->openSession($proposal);
        $this->serviceCallback($firstSession->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->closedCallback($firstSession)->assertOk();

        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($notification, $channels, $notifiable) use ($first) {
            $this->assertSame($first->email, $notifiable->routes['mail']);
            $this->assertStringContainsString('/docs/', $notification->toArray($notifiable)['data']['docs_url']);

            return true;
        });

        $docs = PortalRobotSessionService::offer($proposal->fresh())[$second->id]['at'];
        [$secondSession] = PortalRobotSessionService::start($proposal->fresh(), $second->fresh(), 'at', $docs);
        $this->assertNotNull($secondSession);
        $this->serviceCallback($secondSession->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->closedCallback($secondSession)->assertOk();

        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 2);
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($notification, $channels, $notifiable) use ($second) {
            if (($notifiable->routes['mail'] ?? null) !== $second->email) {
                return false;
            }

            $this->assertNull($notification->toArray($notifiable)['data']['docs_url']);

            return true;
        });
    }

    /**
     * Live run on DEV, 05/11/2026: the session is marked done before its result
     * is filed (seconds, longer when the emails fail). Meanwhile the client's
     * modal read «não foi obtido» for every document and stopped polling,
     * although two were filed a moment later.
     */
    public function test_a_session_still_being_filed_reads_as_running_not_failed(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $session->forceFill(['status' => 'done', 'finished_at' => now()])->save();
        $show = fn () => $this->getJson(route('public.docs.portal.show', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), $this->tab());

        $show()->assertOk()
            ->assertJsonPath('session.active', true)
            ->assertJsonPath('session.documents.0.state', 'pending')
            ->assertJsonPath('session.documents.1.state', 'pending');

        // never filed (a crash): after two minutes it reads as failed again, so the modal cannot wait forever
        $session->forceFill(['finished_at' => now()->subMinutes(3)])->save();
        $show()->assertOk()
            ->assertJsonPath('session.active', false)
            ->assertJsonPath('session.documents.0.state', 'failed');
    }

    public function test_a_failure_after_the_login_is_reported_per_document_one_before_it_is_not(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'failed', ['reason' => 'idle_timeout', 'phase' => 'login'])->assertOk();
        $this->assertSame('idle_timeout', $session->fresh()->reason);
        Notification::assertNothingSent();
        $this->assertSame(0, PortalRobotRun::count());

        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab());
        $other = $this->process();
        $s2 = $this->openSession($other);
        $this->serviceCallback($s2->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($s2->uuid, 'failed', ['reason' => 'collect_timeout', 'phase' => 'collecting'])->assertOk();
        $run = PortalRobotRun::where('proposal_id', $other->id)->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame(['error', 'error'], array_column($run->documents, 'outcome'));
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class);
        $this->closedCallback($s2, 'ok', true, 'failed', 'collect_timeout')->assertOk();
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class);
        // a callback after the end is refused
        $this->serviceCallback($s2->uuid, 'result', self::resultPayload(['at_irs' => 'ok']))->assertStatus(409);
    }

    public function test_a_session_that_never_reports_back_expires_and_gets_no_new_ticket(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->postJson(route('public.docs.portal.ticket', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab())
            ->assertOk()->assertJsonStructure(['stream' => ['url', 'ticket']]);

        $this->travel(21)->minutes();
        $this->postJson(route('public.docs.portal.ticket', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab())
            ->assertStatus(409)->assertJsonPath('session.status', 'expired');
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok']))->assertStatus(409);
        $this->assertSame(0, Document::where('origin', 'portal')->count());
        // and a new one can be opened
        $this->start($proposal)->assertCreated();
    }

    // -- LF-1628: entry and exit in the process history, the closure email -----

    public function test_lf1628_entry_and_exit_go_to_the_process_history_with_seconds_and_one_closure_email_follows(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $session = $this->openSession($proposal);

        $this->travelTo(now()->setDate(2026, 11, 6)->setTime(14, 3, 27));
        $this->serviceCallback($session->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->assertSame(["Robô dos portais: entrou no Portal das Finanças (titular {$holder->name}) às 06-11-2026 14:03:27."], $this->robotHistory($proposal));
        $entry = ProposalStatusHistory::where('proposal_id', $proposal->id)->whereNull('user_id')->firstOrFail();
        $this->assertSame($proposal->fresh()->proposal_status_id, $entry->proposal_status_id, 'the process keeps its status');
        // a repeated callback writes nothing new
        $this->serviceCallback($session->uuid, 'authenticated', ['how' => 'detected'])->assertStatus(200);
        $this->assertCount(1, $this->robotHistory($proposal));

        $this->travelTo(now()->setTime(14, 5, 9));
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        $this->travelTo(now()->setTime(14, 5, 12));
        $this->closedCallback($session)->assertOk();

        $this->assertSame('Robô dos portais: saiu do Portal das Finanças às 06-11-2026 14:05:12 — sessão no portal terminada: sim; documentos obtidos: 2 de 2.', $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertSame($holder->email, $email['to']);
        $this->assertSame('done', $email['data']['outcome']);
        $this->assertTrue($email['data']['access_closed']);
        $this->assertSame('06-11-2026 às 14:03:27', $email['data']['entered_at']);
        $this->assertSame('14:05:12', $email['data']['closed_at']);
        $this->assertSame('Documentos do Portal das Finanças: acesso encerrado — Processo ' . $proposal->number, $email['subject']);
        $this->assertStringContainsString('Entrada no portal: 06-11-2026 às 14:03:27. Saída do portal: 14:05:12.', preg_replace('/\s+/', ' ', $email['html']));
        $this->assertStringContainsString('Confirmamos que o acesso ao portal foi encerrado', $email['html']);

        // the service retries `closed`: still OK, nothing written or sent twice
        $this->closedCallback($session)->assertOk();
        $this->assertCount(2, $this->robotHistory($proposal));
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 1);
    }

    public function test_lf1628_the_email_is_formal_and_never_claims_a_closure_the_service_did_not_confirm(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'error']))->assertOk();
        $this->closedCallback($session, 'failed')->assertOk();

        $this->assertStringContainsString('sessão no portal terminada: não confirmada; documentos obtidos: 1 de 2.', $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertFalse($email['data']['access_closed']);
        $this->assertStringContainsString('sessão terminada', $email['subject']);
        $this->assertStringNotContainsString('acesso encerrado', $email['subject']);
        $this->assertStringNotContainsString('Confirmamos que o acesso ao portal foi encerrado', $email['html']);
        $this->assertStringContainsString('recomendamos que termine a sessão no portal', $email['html']);
        $this->assertStringContainsString('Exmo.(a) Senhor(a)', $email['html']);
        foreach (['pediste', 'carrega-o', 'carrega-os', 'tens de', 'foste tu', 'Olá'] as $informal) {
            $this->assertStringNotContainsString($informal, $email['html'], "informal «{$informal}» in the client email");
        }
        $this->assertStringContainsString('Carregar os documentos em falta', $email['html']);
    }

    public function test_lf1628_a_session_cancelled_or_timed_out_before_the_login_still_tells_the_client_but_one_never_opened_does_not(): void
    {
        Notification::fake();
        // cancelled by the client while on the login page
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'streaming', [])->assertOk();
        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab())->assertOk();
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);
        $this->closedCallback($session, 'none', false, 'failed', 'cancelled')->assertOk();
        $this->assertStringContainsString('sem entrada do robô (cancelada pelo cliente).', $this->robotHistory($proposal)[0]);
        $email = $this->closureEmail();
        $this->assertSame('cancelled', $email['data']['outcome']);
        $this->assertTrue($email['data']['access_closed'], 'nobody was logged in: nothing left open');
        $this->assertNull($email['data']['entered_at']);
        $this->assertStringContainsString('A sessão foi cancelada a seu pedido', $email['html']);

        // the client got in, but the login time ran out before the robot started: the service logged out first
        // LF-101121: the history line is stamped to the second; freeze the clock so a second tick between the
        // callback and the assertion cannot make it differ (seen 18/11 on 34bcac4 and 22/11 on 7f8fe40)
        $this->freezeSecond();
        $other = $this->process();
        $s2 = $this->openSession($other);
        $this->serviceCallback($s2->uuid, 'failed', ['reason' => 'login_timeout', 'phase' => 'login'])->assertOk();
        $this->closedCallback($s2, 'ok', false, 'failed', 'login_timeout')->assertOk();
        $this->assertSame([sprintf('Robô dos portais: ligação ao Portal das Finanças terminada às %s sem entrada do robô (o tempo para entrar no portal terminou); sessão no portal terminada: sim.', now()->format('d-m-Y H:i:s'))], $this->robotHistory($other));
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 2);

        // the client's page never connected (André Q2 a: no access opened → history only)
        $third = $this->process();
        $s3 = $this->openSession($third);
        $this->serviceCallback($s3->uuid, 'failed', ['reason' => 'client_never_connected', 'phase' => 'waiting'])->assertOk();
        $this->closedCallback($s3, 'none', false, 'failed', 'client_never_connected')->assertOk();
        $this->assertStringContainsString('sem entrada do robô (a ligação ao portal não chegou a abrir)', $this->robotHistory($third)[0]);
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 2);
    }

    public function test_lf1628_a_service_that_is_busy_or_down_writes_the_history_and_sends_nothing(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $this->streamDown = true;
        $this->start($proposal)->assertStatus(422);
        $this->assertSame('service_unavailable', PortalRobotSession::latest('id')->first()->reason);
        $this->assertCount(1, $this->robotHistory($proposal));
        $this->assertStringContainsString('sem entrada do robô (o serviço de ligação aos portais não estava disponível).', $this->robotHistory($proposal)[0]);
        Notification::assertNothingSent();

        // a late sweep does not touch it: its exit is already written
        $this->travel(30)->minutes();
        $this->assertSame(0, PortalRobotSessionService::sweep());
        $this->assertCount(1, $this->robotHistory($proposal));
    }

    public function test_lf1628_a_refused_run_is_in_the_history_and_the_client_is_still_told(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        // the process closed while the robot was in the portal
        $proposal->forceFill(['stage' => Proposal::COMPLETED_STAGES[0]])->save();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        $this->assertSame('refused', PortalRobotRun::firstOrFail()->status);
        $this->closedCallback($session)->assertOk();

        $rows = $this->robotHistory($proposal);
        $this->assertCount(3, $rows);
        $this->assertMatchesRegularExpression('/^Robô dos portais: corrida no Portal das Finanças recusada às [\d-]+ [\d:]+: o processo está fechado\.$/u', $rows[1]);
        $email = $this->closureEmail();
        $this->assertSame('refused', $email['data']['outcome']);
        $this->assertStringContainsString('Os documentos não foram integrados no processo: o processo está fechado', preg_replace('/\s+/', ' ', $email['html']));
        $this->assertStringNotContainsString('Carregar os documentos em falta', $email['html'], 'a closed process takes no upload');
    }

    public function test_lf1628_another_taxpayers_account_flagged_by_the_service_reads_as_a_refusal_with_the_upload_kept(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        // the stream service compared the portal account with the holder and flagged every document
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'identity_mismatch', 'at_domicilio' => 'identity_mismatch']))->assertOk();
        $this->closedCallback($session)->assertOk();

        $this->assertMatchesRegularExpression('/^Robô dos portais: corrida no Portal das Finanças recusada às [\d-]+ [\d:]+: a conta do portal não corresponde ao titular\.$/u', $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertSame('refused', $email['data']['outcome']);
        $this->assertSame('a conta do portal não corresponde ao titular', $email['data']['reason_label']);
        $this->assertTrue($email['data']['can_upload'], 'the client can still upload by hand');
        $this->assertStringContainsString('Carregar os documentos em falta', $email['html']);
    }

    public function test_lf1628_a_session_past_the_ceiling_is_ended_by_the_sweep_and_its_exit_comes_from_the_service(): void
    {
        Notification::fake();
        Http::fake(['stream.test/*' => Http::response(['state' => 'waiting'], 201)]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();

        // inside the ceiling: nothing to do
        $this->travel(10)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $this->assertSame('collecting', $session->fresh()->status);

        // past it: expired at the ceiling, the service is told to end it, nobody is emailed yet
        $this->travel(11)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $session->refresh();
        $this->assertSame('expired', $session->status);
        $this->assertSame('expired', $session->reason);
        $this->assertSame($session->expires_at->toDateTimeString(), $session->finished_at->toDateTimeString(), 'it ended at the ceiling');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), "/sessions/{$session->uuid}"));
        $this->assertCount(1, $this->robotHistory($proposal));
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);

        // the service ends it and reports: the real exit, and the email says what it did
        $this->closedCallback($session, 'ok', true, 'failed', 'cancelled')->assertOk();
        $this->assertStringStartsWith('Robô dos portais: saiu do Portal das Finanças', $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertSame('expired', $email['data']['outcome']);
        $this->assertTrue($email['data']['access_closed']);
        $this->assertSame(0, PortalRobotSessionService::sweep());
    }

    public function test_lf1628_a_session_the_service_never_reports_on_is_closed_by_the_sweep_with_the_honest_wording(): void
    {
        Notification::fake();
        Http::fake(['stream.test/*' => Http::response(['state' => 'waiting'], 201)]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $this->travel(21)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $ceiling = $session->fresh()->expires_at;

        // no `closed` within the grace: the platform closes it, with the time it really ended
        $this->travel(PortalRobotSessionService::CLOSED_GRACE_MINUTES + 1)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $stamp = $ceiling->copy()->timezone(config('app.timezone'))->format('d-m-Y H:i:s');
        $this->assertSame("Robô dos portais: sessão no Portal das Finanças expirada às {$stamp} (limite da plataforma); saída do robô não confirmada pelo serviço; documentos obtidos: 0 de 2.", $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertSame('expired', $email['data']['outcome']);
        $this->assertFalse($email['data']['access_closed']);
        $this->assertFalse($email['data']['browser_confirmed']);
        $this->assertSame($ceiling->copy()->timezone(config('app.timezone'))->format('H:i:s'), $email['data']['closed_at']);
        $this->assertStringContainsString('eliminado automaticamente, no máximo 20 minutos', $email['html']);
        $this->assertStringNotContainsString('foi eliminado às', $email['html'], 'never claims a destruction nobody confirmed');
        $this->assertStringContainsString('<title>Documentos do portal: sessão terminada', $email['html']);

        // a late `closed` and another sweep add nothing
        $this->closedCallback($session)->assertOk();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $this->assertCount(2, $this->robotHistory($proposal));
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 1);
    }

    public function test_lf1628_a_session_nobody_connected_to_expires_without_an_email(): void
    {
        Notification::fake();
        Http::fake(['stream.test/*' => Http::response(['state' => 'waiting'], 201)]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->assertSame('waiting', $session->status);
        $this->travel(21)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $this->assertSame('client_never_connected', $session->fresh()->reason);
        $this->travel(PortalRobotSessionService::CLOSED_GRACE_MINUTES + 1)->minutes();
        $this->artisan('portal-robot:sweep')->assertSuccessful();
        $this->assertStringContainsString('(a ligação ao portal não chegou a abrir); saída do robô não confirmada', $this->robotHistory($proposal)[0]);
        Notification::assertNothingSent();
    }

    public function test_lf1628_a_closed_that_arrives_while_the_result_is_still_filing_waits_for_it(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        // result() marked it done; the import is still running (the service gave up waiting after 60 s)
        $session->forceFill(['status' => 'done', 'finished_at' => now()])->save();
        $this->closedCallback($session)->assertOk();
        $this->assertNull($session->fresh()->exit_logged_at, 'not closed before the documents are filed');
        $this->assertSame('ok', $session->fresh()->logout_status);
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);

        // the import ends: what fileResult() does last
        $run = PortalRobotRun::create(['proposal_id' => $proposal->id, 'account_holder_id' => $session->account_holder_id, 'source' => 'session', 'status' => 'ok', 'finished_at' => now(),
            'documents' => [['doc' => 'at_irs', 'part' => null, 'outcome' => 'filed', 'document_id' => null], ['doc' => 'at_domicilio', 'part' => null, 'outcome' => 'filed', 'document_id' => null]]]);
        $session->forceFill(['portal_robot_run_id' => $run->id])->save();
        PortalRobotSessionService::closeIfReported($session);
        $this->assertStringContainsString('sessão no portal terminada: sim; documentos obtidos: 2 de 2.', $this->robotHistory($proposal)[1]);
        $this->assertSame('done', $this->closureEmail()['data']['outcome']);
    }

    public function test_lf1628_the_social_security_portal_reads_with_its_own_article(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $this->start($proposal, 'ss', ['ss_nao_divida'])->assertCreated();
        $session = PortalRobotSession::latest('id')->firstOrFail();
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['ss_nao_divida' => 'ok']))->assertOk();
        $this->closedCallback($session)->assertOk();
        $rows = $this->robotHistory($proposal);
        $this->assertStringStartsWith("Robô dos portais: entrou na Segurança Social Direta (titular {$holder->name})", $rows[0]);
        $this->assertStringStartsWith('Robô dos portais: saiu da Segurança Social Direta', $rows[1]);
        $email = $this->closureEmail();
        $this->assertSame('Documentos da Segurança Social Direta: acesso encerrado — Processo ' . $proposal->number, $email['subject']);
        $this->assertStringContainsString('documentos na Segurança Social Direta, relativa ao processo', $email['html']);
    }

    public function test_lf1628_a_finished_session_whose_closed_never_comes_gets_one_email_after_the_grace(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        // the result alone does not email the client (it waits for the exit); the team is told at once
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class);

        $this->travel(PortalRobotSessionService::CLOSED_GRACE_MINUTES - 1)->minutes();
        $this->assertSame(0, PortalRobotSessionService::sweep());
        $this->travel(2)->minutes();
        $this->assertSame(1, PortalRobotSessionService::sweep());
        $this->assertMatchesRegularExpression('/^Robô dos portais: sessão no Portal das Finanças terminada às [\d-]+ [\d:]+; saída do robô não confirmada pelo serviço; documentos obtidos: 2 de 2\.$/u', $this->robotHistory($proposal)[1]);
        $email = $this->closureEmail();
        $this->assertSame('done', $email['data']['outcome']);
        $this->assertFalse($email['data']['access_closed']);
        $this->assertStringContainsString('Fim da sessão:', $email['html']);
        $this->assertStringNotContainsString('Saída do portal', $email['html'], 'no exit nobody confirmed');
        $this->assertSame(0, PortalRobotSessionService::sweep());
    }

    public function test_lf1628_a_lost_failed_callback_is_applied_when_closed_arrives(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        // `failed` (collect timeout) never reached the platform; `closed` does
        $this->closedCallback($session, 'ok', true, 'failed', 'collect_timeout')->assertOk();
        $session->refresh();
        $this->assertSame('failed', $session->status);
        $this->assertSame('collect_timeout', $session->reason);
        $this->assertSame(['error', 'error'], array_column(PortalRobotRun::firstOrFail()->documents, 'outcome'));
        $this->assertStringContainsString('documentos obtidos: 0 de 2', $this->robotHistory($proposal)[1]);
        $this->assertSame('none', $this->closureEmail()['data']['outcome']);
    }

    public function test_lf1628_with_the_email_off_in_email_settings_nothing_is_sent_but_the_history_is_written(): void
    {
        Notification::fake();
        $type = EmailNotificationType::where('key', 'funding_portal_documents_client')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        $this->closedCallback($session)->assertOk();
        Notification::assertSentOnDemandTimes(FundingPortalDocumentsClientNotification::class, 0);
        $this->assertCount(2, $this->robotHistory($proposal));
        $this->assertNotNull($session->fresh()->client_notified_at, 'not retried by the sweep either');
    }

    public function test_lf1628_closed_needs_the_signature_like_every_callback(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'closed', ['logout' => 'ok'], 't=1,v1=' . str_repeat('0', 64))->assertStatus(401);
        $this->assertNull($session->fresh()->exit_logged_at);
    }

    public function test_lf1628_the_sweep_runs_every_minute_and_sessions_ended_before_the_deploy_are_never_emailed(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'portal-robot:sweep'));
        $this->assertNotNull($event, 'portal-robot:sweep is scheduled');
        $this->assertSame('* * * * *', $event->expression);

        // a session that ended before this deploy (no exit/notification stamps), and a live one
        Notification::fake();
        $proposal = $this->process();
        $old = $this->openSession($proposal);
        $old->forceFill(['status' => 'done', 'finished_at' => now()->subDays(2), 'exit_logged_at' => null, 'client_notified_at' => null])->save();
        $other = $this->process();
        $live = $this->openSession($other);
        // still «streaming» on paper, days past its ceiling (status is only refreshed on read)
        $third = $this->process();
        $stale = $this->openSession($third);
        $stale->forceFill(['status' => 'streaming', 'expires_at' => now()->subDays(3), 'exit_logged_at' => null])->save();
        (require database_path('migrations/2026_11_06_140000_add_portal_robot_session_closure.php'))->up();

        $this->assertNotNull($old->fresh()->exit_logged_at);
        $this->assertNotNull($old->fresh()->client_notified_at);
        $this->assertNotNull($stale->fresh()->client_notified_at);
        $this->assertNull($live->fresh()->exit_logged_at, 'a live session keeps the new behaviour');
        PortalRobotSessionService::sweep();
        $this->travel(PortalRobotSessionService::CLOSED_GRACE_MINUTES + 1)->minutes();
        Http::fake(['stream.test/*' => Http::response('', 204)]);
        PortalRobotSessionService::sweep();
        Notification::assertNothingSent();
        $this->assertSame([], $this->robotHistory($proposal));
        $this->assertSame([], $this->robotHistory($third));
    }

    public function test_lf1629_the_page_re_reads_its_sessions_without_the_uuid(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', [])->assertOk();
        $other = $this->process();

        $r = $this->getJson(route('public.docs.portal.index', ['token' => $proposal->docs_request_token]))->assertOk();
        $this->assertSame('collecting', $r->json('sessions.0.status'));
        $this->assertTrue($r->json('sessions.0.active'));
        $this->assertSame($this->holder($proposal)->id, $r->json('sessions.0.holder_id'));
        $this->assertStringNotContainsString($session->uuid, $r->getContent(), 'never the uuid (MED-1)');
        // the same list the page gets on load
        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('portalRobot.sessions', $r->json('sessions')));
        // another process's link sees only its own
        $this->getJson(route('public.docs.portal.index', ['token' => $other->docs_request_token]))->assertOk()->assertJsonPath('sessions', []);
        // flag off: as if it did not exist
        config(['portal_robot.enabled' => false]);
        $this->getJson(route('public.docs.portal.index', ['token' => $proposal->docs_request_token]))->assertNotFound();
    }

    /**
     * LF-100687 (DEV, process 5097, 09/11/2026): the client removed the
     * certificate the robot had filed, and the result card still read
     * «obtido e enviado à nossa equipa» while the same certificate was
     * offered again just below it.
     */
    public function test_lf100687_a_filed_document_the_client_removed_reads_as_removed_and_is_offered_again(): void
    {
        $proposal = $this->process();
        $token = $proposal->docs_request_token;
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        $docs = Document::where('proposal_id', $proposal->id)->where('origin', 'portal')->get();
        $this->assertCount(2, $docs);
        $row = collect(PortalRobotRun::findOrFail($session->fresh()->portal_robot_run_id)->documents)->firstWhere('doc', 'at_domicilio');
        $this->assertSame('filed', $row['outcome']);
        $domicilio = Document::findOrFail($row['document_id']);

        $this->delete(route('public.docs.delete', $token), ['document_id' => $domicilio->id])->assertSessionHasNoErrors();
        $this->assertNull(Document::find($domicilio->id), 'the client removed it');

        $states = fn (array $s) => array_column($s['documents'], 'state', 'doc');
        $index = $this->getJson(route('public.docs.portal.index', ['token' => $token]))->assertOk();
        $this->assertSame(['at_irs' => 'filed', 'at_domicilio' => 'removed'], $states($index->json('sessions.0')));
        $show = $this->getJson(route('public.docs.portal.show', ['token' => $token, 'uuid' => $session->uuid]), $this->tab())->assertOk();
        $this->assertSame(['at_irs' => 'filed', 'at_domicilio' => 'removed'], $states($show->json('session')));
        // the same certificate is on offer again, the IRS proof (still there) is not
        $offered = [];
        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertInertia(function (AssertableInertia $page) use (&$offered) {
                $offered = collect($page->toArray()['props']['portalRobot']['offers'])->where('portal', 'at')->flatMap(fn ($o) => array_column($o['docs'], 'doc'))->all();
            });
        $this->assertContains('at_domicilio', $offered);
        $this->assertNotContains('at_irs', $offered);

        // the client uploads his own copy by hand: the robot's line stays «removed», the certificate is no longer offered
        $this->post(route('public.docs.upload', $token), [
            'required_document_id' => $domicilio->funding_required_document_id,
            'account_holder_id'    => $this->holder($proposal)->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('domicilio.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $index = $this->getJson(route('public.docs.portal.index', ['token' => $token]))->assertOk();
        $this->assertSame('removed', $states($index->json('sessions.0'))['at_domicilio']);
        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertInertia(function (AssertableInertia $page) use (&$offered) {
                $offered = collect($page->toArray()['props']['portalRobot']['offers'] ?? [])->where('portal', 'at')->flatMap(fn ($o) => array_column($o['docs'], 'doc'))->all();
            });
        $this->assertNotContains('at_domicilio', $offered);

        // a document taken away by the platform (purged), not by the client, reads the same: no longer «obtido e enviado»
        $irs = collect(PortalRobotRun::findOrFail($session->fresh()->portal_robot_run_id)->documents)->firstWhere('doc', 'at_irs');
        Document::whereKey($irs['document_id'])->update(['purged_at' => now()]);
        $index = $this->getJson(route('public.docs.portal.index', ['token' => $token]))->assertOk();
        $this->assertSame(['at_irs' => 'removed', 'at_domicilio' => 'removed'], $states($index->json('sessions.0')));
    }

    public function test_a_slot_shared_by_two_portal_documents_keeps_offering_the_other_one(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal, ['at_irs', 'at_nao_divida']);
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_nao_divida' => 'ok']))->assertOk();

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                // the IRS slot also wants the nota de liquidação, the não dívida slot also the SS one
                ->where('portalRobot.offers.0.docs', fn ($docs) => collect($docs)->pluck('doc')->all() === ['at_liquidacao', 'at_domicilio', 'at_predial_negativa'])
                ->where('portalRobot.offers.1.docs.0.doc', 'ss_nao_divida')
                ->where('portalRobot.sessions.0.status', 'done'));
    }

    public function test_lf100660_a_hand_upload_in_a_shared_slot_stops_offering_both_of_its_documents(): void
    {
        $proposal = $this->process();
        $token = $proposal->docs_request_token;
        $irsSlot = (int) \App\Models\FundingRequiredDocument::forType('Financiamento a 100%')->where('title', 'Declaração de IRS + Nota de Liquidação')->value('id');
        // the client uploads one IRS file by hand: it does not say which of the two it is
        $this->post(route('public.docs.upload', $token), [
            'required_document_id' => $irsSlot,
            'account_holder_id'    => $this->holder($proposal)->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('irs.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $offered = [];
        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertInertia(function (AssertableInertia $page) use (&$offered) {
                $offered = collect($page->toArray()['props']['portalRobot']['offers'] ?? [])->where('portal', 'at')->flatMap(fn ($o) => array_column($o['docs'], 'doc'))->all();
            });
        $this->assertNotContains('at_irs', $offered);
        $this->assertNotContains('at_liquidacao', $offered, 'the slot was submitted by hand: the other half is not offered either');
        // the other portal documents are still on offer
        $this->assertContains('at_domicilio', $offered);

        $this->start($proposal, 'at', ['at_liquidacao'])->assertStatus(422);
        $this->start($proposal, 'at', ['at_domicilio'])->assertCreated();
    }

    /** The same vector is checked on the Node side (tools/portal-robot/test/stream-unit.test.mjs). */
    public function test_the_signature_matches_the_stream_service_byte_for_byte(): void
    {
        config(['portal_robot.stream.secret' => 'contract-secret-0123456789-0123456789-ab']);
        $path = '/internal/portal-robot/sessions/abc/result';
        $vector = 't=1900000000,v1=394dc3a5442e7dc07aa35e3b76483cbd89dc948c47769b588aa59c421fa101aa';
        $this->assertSame($vector, PortalRobotSigner::sign('POST', $path, '{"a":1}', 1900000000));
        $this->assertTrue(PortalRobotSigner::verify($vector, 'POST', $path, '{"a":1}', 1900000000));
        $this->assertFalse(PortalRobotSigner::verify($vector, 'POST', $path, '{"a":1}', 1900000301));
    }

    public function test_the_session_row_holds_ids_and_codes_only(): void
    {
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $this->openSession($proposal);
        $row = (array) \Illuminate\Support\Facades\DB::table('portal_robot_sessions')->first();
        $dump = json_encode($row);
        foreach ([$holder->name, $holder->email, '245678913', $proposal->docs_request_token] as $personal) {
            $this->assertStringNotContainsString($personal, $dump);
        }
    }

    public function test_rgpd_withdrawal_deletes_the_sessions(): void
    {
        $proposal = $this->process();
        $this->openSession($proposal);
        $method = new \ReflectionMethod(\App\Services\RgpdConsentWithdrawalService::class, 'deletePortalRobotRuns');
        $method->setAccessible(true);
        $method->invoke(null, $proposal);
        $this->assertSame(0, PortalRobotSession::count());
    }

    // -- review of #805 ---------------------------------------------------------

    public function test_med1_only_the_tab_that_opened_the_session_reads_it_gets_tickets_or_cancels_and_the_page_never_shows_the_uuid(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $token = $proposal->docs_request_token;
        $routes = [
            fn (array $h) => $this->getJson(route('public.docs.portal.show', ['token' => $token, 'uuid' => $session->uuid]), $h),
            fn (array $h) => $this->postJson(route('public.docs.portal.ticket', ['token' => $token, 'uuid' => $session->uuid]), [], $h),
            fn (array $h) => $this->postJson(route('public.docs.portal.cancel', ['token' => $token, 'uuid' => $session->uuid]), [], $h),
        ];
        foreach ($routes as $call) {
            $call([])->assertNotFound();
            $call($this->tab(str_repeat('0', 64)))->assertNotFound();
        }
        $this->assertSame('waiting', $session->fresh()->status, 'a second tab cannot cancel either');

        // the page props: the session is listed, without its uuid
        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('portalRobot.sessions.0.status', 'waiting')
                ->missing('portalRobot.sessions.0.id')
                ->where('portalRobot.consent.version', PortalRobotSessionService::CONSENT_VERSION)
                ->where('portalRobot', fn ($p) => ! str_contains(json_encode($p), $session->uuid)));

        $routes[0]($this->tab())->assertOk()->assertJsonPath('session.id', $session->uuid);
        $routes[1]($this->tab())->assertOk()->assertJsonStructure(['stream' => ['url', 'ticket']]);
        $routes[2]($this->tab())->assertOk()->assertJsonPath('session.status', 'cancelled');
    }

    public function test_low7_start_requires_the_consent_and_the_current_text_version(): void
    {
        $proposal = $this->process();
        $this->start($proposal, consent: [])->assertStatus(422)->assertJsonValidationErrors(['consent', 'consent_version']);
        $this->start($proposal, consent: ['consent' => true, 'consent_version' => 'old'])->assertStatus(422)->assertJsonValidationErrors(['consent_version']);
        $this->assertSame(0, PortalRobotSession::count());
        Http::assertNothingSent();
    }

    public function test_med2_a_holder_without_a_nif_is_not_offered_and_cannot_start(): void
    {
        $proposal = $this->process(nif: null);
        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('portalRobot', null));
        $this->start($proposal)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_med2_another_taxpayers_portal_account_files_nothing_and_both_emails_say_so_without_a_nif(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok'], portalNif: '123456789'))->assertOk();

        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count(), 'nothing filed');
        $run = PortalRobotRun::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('identity_mismatch', $run->refusal);
        $this->assertSame(['identity_mismatch', 'identity_mismatch'], array_column($run->documents, 'outcome'));
        $this->assertStringNotContainsString('123456789', json_encode($run->documents));

        $label = 'a conta do portal não corresponde ao titular';
        $this->closedCallback($session)->assertOk();
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($n, $channels, $notifiable) use ($label) {
            $data = $n->toArray($notifiable)['data'];
            $this->assertSame([], $data['obtained_documents']);
            $this->assertStringContainsString($label, $data['failed_documents'][0]);
            $html = (string) $n->toMail($notifiable)->render();
            $this->assertStringContainsString($label, $html);
            $this->assertStringNotContainsString('123456789', $html);
            $this->assertStringNotContainsString(self::HOLDER_NIF, $html);

            return true;
        });
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) use ($label) {
            $html = (string) $n->toMail($this->creditManager)->render();
            $this->assertStringContainsString($label, $html);
            $this->assertStringNotContainsString('123456789', $html);
            $this->assertStringNotContainsString(self::HOLDER_NIF, $html);

            return true;
        });
        $this->getJson(route('public.docs.portal.show', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), $this->tab())
            ->assertJsonPath('session.documents.0.state', 'failed')
            ->assertJsonPath('session.documents.0.note', $label);
    }

    public function test_med2_a_result_without_the_portal_identity_or_flagged_by_the_robot_files_nothing(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok'], portalNif: null))->assertOk();
        $this->assertSame(0, Document::count());
        $this->assertSame(['identity_unknown', 'identity_unknown'], array_column(PortalRobotRun::firstOrFail()->documents, 'outcome'));

        // the service itself refused (its own check against nif_hmac)
        $other = $this->process();
        $s2 = $this->openSession($other);
        $this->serviceCallback($s2->uuid, 'result', self::resultPayload(['at_irs' => 'identity_mismatch', 'at_domicilio' => 'identity_mismatch']))->assertOk();
        $this->assertSame(0, Document::count());
        $this->assertSame(['identity_mismatch', 'identity_mismatch'], array_column(PortalRobotRun::where('proposal_id', $other->id)->firstOrFail()->documents, 'outcome'));
    }

    /**
     * LF-1628 validation (F2): the service's `authenticated` callback is lost
     * (a deploy, ~4 s of network) while the robot gets in. The legal record
     * must not read «sem entrada do robô» with the documents filed: the entry
     * is recorded without a made-up time, and the exit reads as an exit.
     */
    public function test_lf1628_a_lost_authenticated_callback_still_records_the_entry_without_a_made_up_time(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'streaming', [])->assertOk();
        // no `authenticated`: every retry was lost
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok', 'at_domicilio' => 'ok']))->assertOk();
        $this->closedCallback($session)->assertOk();

        $rows = $this->robotHistory($proposal);
        $this->assertCount(2, $rows);
        $this->assertSame("Robô dos portais: entrou no Portal das Finanças (titular {$holder->name}); hora de entrada não registada pela plataforma.", $rows[0]);
        $this->assertStringStartsWith('Robô dos portais: saiu do Portal das Finanças às ', $rows[1]);
        $this->assertStringEndsWith('— sessão no portal terminada: sim; documentos obtidos: 2 de 2.', $rows[1]);
        $email = $this->closureEmail();
        $this->assertSame('done', $email['data']['outcome']);
        $this->assertSame('não registada', $email['data']['entered_at']);
        $this->assertStringContainsString('Entrada no portal: não registada. Saída do portal: ', preg_replace('/\s+/', ' ', $email['html']));

        // a failed collect with the entry lost: `closed` says the robot entered
        Notification::fake();
        $other = $this->process();
        $s2 = $this->openSession($other);
        $this->serviceCallback($s2->uuid, 'streaming', [])->assertOk();
        $this->closedCallback($s2, 'ok', true, 'failed', 'collect_timeout')->assertOk();
        $rows = $this->robotHistory($other);
        $this->assertCount(2, $rows);
        $this->assertStringEndsWith('hora de entrada não registada pela plataforma.', $rows[0]);
        $this->assertStringContainsString('saiu do Portal das Finanças às ', $rows[1]);
        $this->assertSame('não registada', $this->closureEmail()['data']['entered_at']);
    }

    /**
     * LF-1628 validation (F1): removing a 2nd holder takes his name out of the
     * history lines written about him (LF-100488); the robot's entry row names
     * the holder whose portal account it used, so it is one of them. The 1st
     * holder's row is untouched.
     */
    public function test_lf1628_removing_the_second_holder_takes_his_name_out_of_the_robot_entry_row(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $first = $this->holder($proposal);
        $second = $first->replicate();
        $second->forceFill(['name' => 'Zacarias Segundo Titular', 'email' => 'zacarias.segundo@example.test', 'nif' => '123456789', 'first_holder' => false, 'added_at' => now()->subDay()])->save();
        foreach ($proposal->proposalRgpdConsents()->where('account_holder_id', $first->id)->get() as $consent) {
            $copy = $consent->replicate();
            $copy->forceFill(['account_holder_id' => $second->id, 'client_name' => $second->name, 'client_email' => $second->email, 'client_nif' => '123456789', 'token' => 'rgpd' . bin2hex(random_bytes(12))])->save();
        }

        $s1 = $this->openSession($proposal);
        $this->serviceCallback($s1->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->closedCallback($s1, 'ok', true, 'failed', 'collect_timeout')->assertOk();
        $docs = PortalRobotSessionService::offer($proposal->fresh())[$second->id]['at'] ?? [];
        $this->assertNotSame([], $docs);
        [$s2] = PortalRobotSessionService::start($proposal->fresh(), $second->fresh(), 'at', $docs);
        $this->assertNotNull($s2);
        $this->serviceCallback($s2->uuid, 'authenticated', ['how' => 'detected'])->assertOk();
        $this->closedCallback($s2, 'ok', true, 'failed', 'collect_timeout')->assertOk();
        $this->assertCount(1, array_filter($this->robotHistory($proposal), fn ($d) => str_contains($d, '(titular Zacarias Segundo Titular)')));

        \App\Services\SecondHolderService::remove($proposal->fresh(), $second->fresh(), \App\Models\User::factory()->create());

        $all = ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description')->all();
        foreach ($all as $description) {
            $this->assertStringNotContainsString('Zacarias Segundo Titular', (string) $description);
        }
        $placeholder = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $this->assertCount(1, array_filter($all, fn ($d) => str_starts_with((string) $d, "Robô dos portais: entrou no Portal das Finanças (titular {$placeholder}) às ")));
        $this->assertCount(1, array_filter($all, fn ($d) => str_contains((string) $d, "(titular {$first->name}) às ")), 'the 1st holder keeps hers');
    }

    // -- LF-100869: offer rules no test pinned (audit round 2, mutants on main a824dfb6b) --

    /** Mutant P1 (`rgpdWithdrawn()` dropped from offer()): a holder who withdrew consent gets no portal session. */
    public function test_lf100869_a_process_whose_consent_was_withdrawn_offers_no_portal_session(): void
    {
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $this->assertNotSame([], PortalRobotSessionService::offer($proposal->fresh()), 'live control: offered before the withdrawal');

        // signed, then withdrawn; the stage has not moved yet
        \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['rejected_at' => now()]);
        $this->assertTrue($proposal->fresh()->rgpdWithdrawn());

        $this->assertSame([], PortalRobotSessionService::offer($proposal->fresh()));
        [$session, $message] = PortalRobotSessionService::start($proposal->fresh(), $holder, 'at', ['at_irs']);
        $this->assertNull($session);
        $this->assertNotNull($message);
        $this->assertSame(0, PortalRobotSession::count());
    }

    /** Mutant P5 (per-holder filter dropped from slotFilled()): the 1st holder's certificate does not fill the 2nd holder's slot. */
    public function test_lf100869_one_holders_upload_does_not_fill_the_other_holders_slot(): void
    {
        $proposal = $this->process();
        $first = $this->holder($proposal);
        $second = new AccountHolder();
        $second->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id,
            'name'                => 'Rui Ferreira',
            'email'               => 'rui.ferreira@cliente.test',
            'phone_number'        => '912345679',
            'first_holder'        => false,
            'nif'                 => '123456789',
        ])->save();
        (new \App\Models\ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $second->id,
            'client_email'      => $second->email,
            'client_name'       => $second->name,
            'token'             => 'rgpd' . bin2hex(random_bytes(12)),
            'sent_at'           => now()->subDays(30),
            'signed_at'         => now()->subDays(29),
        ])->save();

        $slot = \App\Models\FundingRequiredDocument::forType('Financiamento a 100%')->where('title', 'Certidão de Domicílio Fiscal – AT')->firstOrFail();
        (new Document())->forceFill(['proposal_id' => $proposal->id, 'funding_required_document_id' => $slot->id, 'account_holder_id' => $first->id, 'name' => 'domicilio.pdf', 'path' => 'x/domicilio.pdf'])->save();

        $offer = PortalRobotSessionService::offer($proposal->fresh());
        $this->assertNotContains('at_domicilio', $offer[$first->id]['at'] ?? []);
        $this->assertContains('at_domicilio', $offer[$second->id]['at'] ?? [], 'the 2nd holder still owes his own certificate');
    }

    /** Mutant P6 (`purged_at` ignored by slotFilled()): a hand upload the platform purged no longer fills the slot. */
    public function test_lf100869_a_purged_hand_upload_is_offered_again(): void
    {
        $proposal = $this->process();
        $holder = $this->holder($proposal);
        $slot = \App\Models\FundingRequiredDocument::forType('Financiamento a 100%')->where('title', 'Certidão de Domicílio Fiscal – AT')->firstOrFail();
        $doc = new Document();
        $doc->forceFill(['proposal_id' => $proposal->id, 'funding_required_document_id' => $slot->id, 'account_holder_id' => $holder->id, 'name' => 'domicilio.pdf', 'path' => 'x/domicilio.pdf'])->save();
        $this->assertNotContains('at_domicilio', PortalRobotSessionService::offer($proposal->fresh())[$holder->id]['at'] ?? []);

        Document::whereKey($doc->id)->update(['purged_at' => now()]);

        $this->assertContains('at_domicilio', PortalRobotSessionService::offer($proposal->fresh())[$holder->id]['at'] ?? []);
    }

    /** Mutant P17 (daily limit counts every session ever): sessions from two days ago do not use up today's tries. */
    public function test_lf100869_the_daily_limit_counts_only_the_last_24_hours(): void
    {
        config(['portal_robot.stream.daily_limit' => 1]);
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]), [], $this->tab())->assertOk();
        $this->start($proposal)->assertStatus(422);

        PortalRobotSession::whereKey($session->id)->update(['created_at' => now()->subDays(2)]);

        $this->start($proposal)->assertCreated();
    }
}
