<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\Proposal;
use App\Notifications\FundingPortalDocumentsClientNotification;
use App\Notifications\FundingPortalDocumentsObtainedNotification;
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

    private bool $streamDown = false;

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

    private function process(array $attributes = []): Proposal
    {
        return $this->makeProcess(
            stage: 'Documentos requisitados',
            financingType: 'Financiamento a 100%',
            attributes: $attributes + ['docs_submitted_at' => null, 'docs_approved_at' => null],
        );
    }

    private function holder(Proposal $proposal): AccountHolder
    {
        return $proposal->proposalDetails()->first()->accountHolders()->first();
    }

    private function start(Proposal $proposal, string $portal = 'at', array $docs = ['at_irs', 'at_domicilio'])
    {
        return $this->postJson(route('public.docs.portal.start', ['token' => $proposal->docs_request_token]), [
            'holder_id' => $this->holder($proposal)->id,
            'portal'    => $portal,
            'docs'      => $docs,
        ]);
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

    /** What the stream service posts: the robot's manifest and the PDFs in base64. */
    private static function resultPayload(array $results): array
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

        return ['manifest' => ['schema' => 'lf1560-portal-robot/1', 'results' => $rows], 'files' => $files];
    }

    private function openSession(Proposal $proposal, array $docs = ['at_irs', 'at_domicilio']): PortalRobotSession
    {
        $this->start($proposal, 'at', $docs)->assertCreated();

        return PortalRobotSession::latest('id')->firstOrFail();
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

        Http::assertSent(function (HttpRequest $request) use ($session, $holder) {
            $body = $request->body();
            $this->assertSame('http://stream.test/sessions', $request->url());
            $this->assertTrue(PortalRobotSigner::verify($request->header(PortalRobotSigner::HEADER)[0] ?? null, 'POST', '/sessions', $body));
            $this->assertSame(['sid' => $session->uuid, 'portal' => 'at', 'docs' => ['at_irs', 'at_domicilio'], 'allow_issue' => true], json_decode($body, true));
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
        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]))->assertOk()
            ->assertJsonPath('session.status', 'cancelled');
        $this->start($proposal)->assertStatus(422);

        $other = $this->process();
        $this->getJson(route('public.docs.portal.show', ['token' => $other->docs_request_token, 'uuid' => $session->uuid]))->assertNotFound();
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

        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class, function ($n, $channels, $notifiable) use ($holder) {
            $this->assertSame($holder->email, $notifiable->routes['mail']);
            $data = $n->toArray($notifiable)['data'];
            $this->assertSame(['Comprovativo de entrega do IRS'], $data['obtained_documents']);
            $this->assertSame(['Certidão de domicílio fiscal — não está disponível no portal'], $data['failed_documents']);
            $html = (string) $n->toMail($notifiable)->render();
            $this->assertStringContainsString('carrega-o à mão', $html);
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
        $this->getJson(route('public.docs.portal.show', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]))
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

    public function test_a_failure_after_the_login_is_reported_per_document_one_before_it_is_not(): void
    {
        Notification::fake();
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->serviceCallback($session->uuid, 'failed', ['reason' => 'idle_timeout', 'phase' => 'login'])->assertOk();
        $this->assertSame('idle_timeout', $session->fresh()->reason);
        Notification::assertNothingSent();
        $this->assertSame(0, PortalRobotRun::count());

        $this->postJson(route('public.docs.portal.cancel', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]));
        $other = $this->process();
        $s2 = $this->openSession($other);
        $this->serviceCallback($s2->uuid, 'authenticated', [])->assertOk();
        $this->serviceCallback($s2->uuid, 'failed', ['reason' => 'collect_timeout', 'phase' => 'collecting'])->assertOk();
        $run = PortalRobotRun::where('proposal_id', $other->id)->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame(['error', 'error'], array_column($run->documents, 'outcome'));
        Notification::assertSentOnDemand(FundingPortalDocumentsClientNotification::class);
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class);
        // a callback after the end is refused
        $this->serviceCallback($s2->uuid, 'result', self::resultPayload(['at_irs' => 'ok']))->assertStatus(409);
    }

    public function test_a_session_that_never_reports_back_expires_and_gets_no_new_ticket(): void
    {
        $proposal = $this->process();
        $session = $this->openSession($proposal);
        $this->postJson(route('public.docs.portal.ticket', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]))
            ->assertOk()->assertJsonStructure(['stream' => ['url', 'ticket']]);

        $this->travel(21)->minutes();
        $this->postJson(route('public.docs.portal.ticket', ['token' => $proposal->docs_request_token, 'uuid' => $session->uuid]))
            ->assertStatus(409)->assertJsonPath('session.status', 'expired');
        $this->serviceCallback($session->uuid, 'result', self::resultPayload(['at_irs' => 'ok']))->assertStatus(409);
        $this->assertSame(0, Document::where('origin', 'portal')->count());
        // and a new one can be opened
        $this->start($proposal)->assertCreated();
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
}
