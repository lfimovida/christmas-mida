<?php

namespace Tests\Feature;

use App\Mail\BreakerMailManager;
use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\MailServerUnavailable;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Support\MailCircuitBreaker;
use App\Support\ReleaseClientEarly;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

/**
 * LF-100506 — o servidor de email em baixo não prende pedidos nem o scheduler.
 *
 * Os testes trocam o mailer por defeito por um transporte falso (contado) que
 * passa pelo BreakerMailManager como o SMTP real: o que se conta é quantas
 * vezes alguém TENTOU ligar.
 */
class MailCircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.disjuntor@example.invalid';

    private BreakerTestTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditManager', 'CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->transport = new BreakerTestTransport();
        $transport = $this->transport;
        Mail::extend('lf_breaker_test', fn () => $transport);
        config([
            'mail.mailers.lf_breaker_test' => ['transport' => 'lf_breaker_test'],
            'mail.default' => 'lf_breaker_test',
        ]);
        Mail::forgetMailers();
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::DOWN_KEY);
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::CAUSE_KEY);
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::RECOVERING_KEY);
    }

    protected function tearDown(): void
    {
        ReleaseClientEarly::$sapi = null;
        parent::tearDown();
    }

    private function seedType(string $key, array $setting): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => $key],
            ['name' => $key, 'description' => 'teste', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            $setting + [
                'is_enabled' => true,
                'recipient_roles' => [],
                'recipient_emails' => [],
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    private function seedClientType(): void
    {
        $this->seedType('funding_approved_client', ['recipient_type' => 'user_related', 'user_related_field' => 'form_email']);
    }

    private function makeProposal(string $stage = 'Banco Selecionado'): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage' => $stage,
            'priority' => 'media',
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 150000]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Cliente Teste',
            'email' => self::CLIENT_EMAIL,
            'phone_number' => '910000000',
            'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email' => self::CLIENT_EMAIL,
            'client_name' => 'Cliente Teste',
            'token' => Str::random(48),
            'sent_at' => now()->subDays(2),
            'signed_at' => now()->subDay(),
        ])->save();

        return $proposal;
    }

    private function sendClientEmail(Proposal $proposal): bool
    {
        return EmailNotificationService::send('funding_approved_client', [
            'proposal_id' => $proposal->id,
            'proposal_number' => $proposal->number,
            'old_stage' => 'Banco Selecionado',
            'new_stage' => 'Crédito Aprovado',
            'client_name' => 'Cliente Teste',
        ], $proposal, self::CLIENT_EMAIL);
    }

    public function test_the_configured_mailer_goes_through_the_breaker_and_the_array_mailer_does_not(): void
    {
        $this->assertInstanceOf(BreakerMailManager::class, app('mail.manager'));
        $this->assertInstanceOf(CircuitBreakerTransport::class, Mail::mailer()->getSymfonyTransport());
        $this->assertNotInstanceOf(CircuitBreakerTransport::class, Mail::mailer('array')->getSymfonyTransport());
    }

    public function test_a_connection_failure_arms_the_breaker_and_the_next_send_makes_no_attempt_until_it_expires(): void
    {
        $this->seedClientType();
        $proposal = $this->makeProposal();

        $this->transport->mode = 'connect_fail';
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertSame(1, $this->transport->calls);
        $this->assertTrue(MailCircuitBreaker::isDown());
        ProposalEmailLog::takeRecordedFailures();

        // Dentro do minuto: nenhuma tentativa, e a falha fica visível com o motivo.
        $this->transport->mode = 'ok';
        $this->travel(30)->seconds();
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertSame(1, $this->transport->calls, 'o disjuntor armado não pode tentar ligar');

        $failures = ProposalEmailLog::takeRecordedFailures($proposal->id);
        $this->assertCount(1, $failures);
        $this->assertSame(MailCircuitBreaker::REASON, $failures[0]['error']);
        $this->assertStringContainsString(MailCircuitBreaker::REASON, ProposalEmailLog::failureWarning($failures));

        $row = ProposalEmailLog::pendingFor($proposal)->first();
        $this->assertNotNull($row, 'a falha ao cliente fica no histórico do processo (LF-1133)');
        $this->assertSame(MailCircuitBreaker::REASON, $row->context['error']);

        // Passado o minuto, volta a tentar — e sai.
        $this->travel(31)->seconds();
        $this->assertFalse(MailCircuitBreaker::isDown());
        $this->assertTrue($this->sendClientEmail($proposal));
        $this->assertSame(2, $this->transport->calls);
    }

    public function test_a_timeout_and_a_421_also_arm_it(): void
    {
        foreach (['timeout', 'greeting_421', 'empty_response'] as $mode) {
            \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::DOWN_KEY);
            $this->transport->mode = $mode;
            try {
                Mail::raw('x', fn ($m) => $m->to('a@example.invalid'));
            } catch (TransportException) {
            }
            $this->assertTrue(MailCircuitBreaker::isDown(), "{$mode} devia armar o disjuntor");
        }
    }

    public function test_a_recipient_rejection_does_not_arm_it(): void
    {
        $this->seedClientType();
        $proposal = $this->makeProposal();

        $this->transport->mode = 'reject_550';
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertFalse(MailCircuitBreaker::isDown(), 'um 5xx a recusar o destinatário é uma resposta do servidor');
        // A recusa fica registada com a mensagem do relay, não com a do disjuntor.
        $failures = ProposalEmailLog::takeRecordedFailures($proposal->id);
        $this->assertStringContainsString('550', $failures[0]['error']);

        $this->transport->mode = 'ok';
        $this->assertTrue($this->sendClientEmail($proposal));
        $this->assertSame(2, $this->transport->calls, 'cada envio tentou ligar');
    }

    /**
     * LF-100519 — the mail host bans the IP after 5 failed logins in an hour:
     * a refused authentication suspends sends for an hour, not a minute, and
     * the blocked sends say why.
     */
    public function test_an_auth_refusal_arms_the_breaker_for_an_hour_with_its_own_reason(): void
    {
        $this->seedClientType();
        $proposal = $this->makeProposal();

        $this->transport->mode = 'auth_535';
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertSame(1, $this->transport->calls);
        $this->assertTrue(MailCircuitBreaker::isDown());
        $this->assertSame(MailCircuitBreaker::CAUSE_AUTH, MailCircuitBreaker::cause());
        $this->assertSame(MailCircuitBreaker::REASON_AUTH, MailCircuitBreaker::reason());
        $failures = ProposalEmailLog::takeRecordedFailures($proposal->id);
        $this->assertStringContainsString('Failed to authenticate', $failures[0]['error'], 'a recusa em si fica com a mensagem do servidor');

        // At 59 minutes it is still armed: no attempt, even with the password already right.
        $this->transport->mode = 'ok';
        $this->travel(59)->minutes();
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertSame(1, $this->transport->calls, 'com o disjuntor armado por AUTH ninguém tenta o login');
        $failures = ProposalEmailLog::takeRecordedFailures($proposal->id);
        $this->assertCount(1, $failures);
        $this->assertSame(MailCircuitBreaker::REASON_AUTH, $failures[0]['error']);
        $this->assertStringContainsString(MailCircuitBreaker::REASON_AUTH, ProposalEmailLog::failureWarning($failures));
        $row = ProposalEmailLog::pendingFor($proposal)->first();
        $this->assertSame(MailCircuitBreaker::REASON_AUTH, $row->context['error']);

        // After the hour: half-open, one send probes the server and gets through.
        $this->travel(2)->minutes();
        $this->assertFalse(MailCircuitBreaker::isDown());
        $this->assertTrue(MailCircuitBreaker::recovering());
        $this->assertTrue($this->sendClientEmail($proposal));
        $this->assertSame(2, $this->transport->calls);
        $this->assertNull(MailCircuitBreaker::cause());
        $this->assertSame(MailCircuitBreaker::REASON, MailCircuitBreaker::reason());
    }

    /** LF-100519 — the probe after the hour still refused: re-arms for another hour, not a minute. */
    public function test_a_probe_still_refused_rearms_for_another_hour(): void
    {
        $this->transport->mode = 'auth_535';
        try {
            Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));
        } catch (TransportException) {
        }
        $this->assertSame(1, $this->transport->calls);

        $this->travel(61)->minutes();
        $this->assertFalse(MailCircuitBreaker::isDown());
        try {
            Mail::raw('b', fn ($m) => $m->to('b@example.invalid'));
        } catch (TransportException) {
        }
        $this->assertSame(2, $this->transport->calls, 'uma prova, e só uma');
        $this->assertTrue(MailCircuitBreaker::isDown());
        $this->assertNull(\App\Support\MailGuardStore::cache()->get(MailCircuitBreaker::PROBE_KEY));

        $this->travel(59)->minutes();
        $this->assertTrue(MailCircuitBreaker::isDown(), 'rearmado por uma hora, não por um minuto');
        try {
            Mail::raw('c', fn ($m) => $m->to('c@example.invalid'));
        } catch (MailServerUnavailable $e) {
            $this->assertSame(MailCircuitBreaker::REASON_AUTH, $e->getMessage());
        }
        $this->assertSame(2, $this->transport->calls);

        // Two failed logins in two hours: one per hour in total.
    }

    /** LF-100519 — the scheduler postpones reminders while authentication is refused. */
    public function test_the_scheduler_postpones_while_auth_is_refused(): void
    {
        $this->transport->mode = 'auth_535';
        try {
            Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));
        } catch (TransportException) {
        }

        $this->travel(30)->minutes();
        $this->assertTrue(MailCircuitBreaker::shouldPostpone());
    }

    /** LF-100519 — the log warning names the host and when the next attempt is. */
    public function test_the_trip_is_logged_with_the_host_and_the_next_attempt(): void
    {
        config(['mail.mailers.lf_breaker_test.host' => 'mail.example.invalid']);
        Log::spy();

        $this->transport->mode = 'auth_535';
        try {
            Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));
        } catch (TransportException) {
        }

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
            return str_contains($message, 'autenticação recusada')
                && ($context['host'] ?? null) === 'mail.example.invalid'
                && isset($context['next_attempt_at'])
                && now()->addSeconds(MailCircuitBreaker::AUTH_DOWN_SECONDS)->diffInSeconds(\Carbon\Carbon::parse($context['next_attempt_at'])) < 5
                && ($context['code'] ?? null) === 535;
        })->once();
    }

    public function test_the_classifier(): void
    {
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new TransportException('Connection could not be established with host "x": refused')));
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new TransportException('Connection to "x" timed out.')));
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new UnexpectedResponseException('got ', 0)));
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new UnexpectedResponseException('421 closing', 421)));
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new UnexpectedResponseException('550 user unknown', 550)));
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new UnexpectedResponseException('450 busy', 450)));
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new TransportException('Failed to authenticate', 535)));
        // Uma recusa do remetente sem código (como a do SenderRejectingTransport) não é o servidor em baixo.
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new TransportException('Expected response code "250" but got code "550", with message "550 Sender verify failed".')));
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new TransportException('Connection to "mail.x:465" has been closed unexpectedly.')));
        $this->assertTrue(MailCircuitBreaker::isConnectionFailure(new TransportException('Unable to write bytes on the wire.')));
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new MailServerUnavailable()));
        $this->assertFalse(MailCircuitBreaker::isConnectionFailure(new \RuntimeException('view not found')));

        // LF-100519: authentication refusals.
        $this->assertTrue(MailCircuitBreaker::isAuthRefusal(new TransportException('Failed to authenticate on SMTP server with username "x" using the following authenticators: "LOGIN", "PLAIN".', 535)));
        $this->assertTrue(MailCircuitBreaker::isAuthRefusal(new TransportException('Failed to authenticate on SMTP server with username "x" using the following authenticators: "LOGIN".', 0)), 'sem código útil, o texto chega');
        $this->assertTrue(MailCircuitBreaker::isAuthRefusal(new UnexpectedResponseException('530 5.7.0 Authentication required', 530)));
        $this->assertFalse(MailCircuitBreaker::isAuthRefusal(new UnexpectedResponseException('550 user unknown', 550)));
        $this->assertFalse(MailCircuitBreaker::isAuthRefusal(new TransportException('Connection to "x" timed out.')));
        $this->assertFalse(MailCircuitBreaker::isAuthRefusal(new MailServerUnavailable(null, MailCircuitBreaker::REASON_AUTH)));
        $this->assertFalse(MailCircuitBreaker::isAuthRefusal(new \RuntimeException('Failed to authenticate elsewhere')), 'só falhas de transporte');
    }

    public function test_breaker_armed_the_stage_change_still_saves_and_warns_that_the_client_email_did_not_go(): void
    {
        $this->seedClientType();
        $proposal = $this->makeProposal();
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');

        MailCircuitBreaker::trip(new TransportException('teste'));

        $response = $this->actingAs($gc)
            ->withHeader('X-Inertia', 'true')
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Crédito Aprovado']);

        $response->assertRedirect();
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertSame(0, $this->transport->calls);
        $this->assertStringContainsString(MailCircuitBreaker::REASON, (string) session('warning'));
    }

    /**
     * O servidor de email pendurado (2 s por envio): a resposta da mudança de
     * etapa já está pronta antes de o aviso interno sair, e vai auto-delimitada
     * (Content-Length + Connection: close) para o mod_php libertar o browser.
     */
    public function test_the_stage_change_responds_before_the_internal_email_is_attempted(): void
    {
        $this->seedType('funding_stage_changed', ['recipient_type' => 'roles', 'recipient_roles' => ['CEO'], 'user_related_field' => null]);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal('Documentos Aprovados');
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');

        ReleaseClientEarly::$sapi = 'apache2handler';
        $this->transport->mode = 'hang';
        $this->transport->hangSeconds = 2.0;

        $handledAt = null;
        $handledResponse = null;
        Event::listen(RequestHandled::class, function (RequestHandled $e) use (&$handledAt, &$handledResponse) {
            $handledAt = microtime(true);
            $handledResponse = $e->response;
        });

        $start = microtime(true);
        $this->actingAs($gc)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertOk();

        $this->assertNotNull($handledAt);
        $this->assertLessThan(1.0, $handledAt - $start, 'a resposta esperou pelo email');
        $this->assertSame(1, $this->transport->calls, 'o aviso interno saiu (depois da resposta)');
        $this->assertGreaterThanOrEqual($handledAt, $this->transport->startedAt[0], 'o envio começou antes de a resposta estar pronta');

        $this->assertSame((string) strlen($handledResponse->getContent()), $handledResponse->headers->get('Content-Length'));
        $this->assertSame('close', $handledResponse->headers->get('Connection'));
    }

    /**
     * LF-100515 — gravar uma nota interna (sem destinatário nem canal) não
     * espera pelo email «Nova nota» à gestão de crédito: a resposta está pronta
     * antes do envio, vai auto-delimitada, e o sino gerido continua a ser
     * gravado (depois da resposta) — um só por nota (LF-100453).
     */
    public function test_an_internal_note_responds_before_the_team_email_is_attempted(): void
    {
        $this->seedType('process_note_added', ['recipient_type' => 'roles', 'recipient_roles' => ['CreditManager'], 'user_related_field' => null]);
        $proposal = $this->makeProposal('Documentos Aprovados');
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal->forceFill(['creator_id' => $gc->id, 'assigned_id' => $gc->id])->save();

        ReleaseClientEarly::$sapi = 'apache2handler';
        $this->transport->mode = 'hang';
        $this->transport->hangSeconds = 2.0;

        $handledAt = null;
        $handledResponse = null;
        Event::listen(RequestHandled::class, function (RequestHandled $e) use (&$handledAt, &$handledResponse) {
            $handledAt = microtime(true);
            $handledResponse = $e->response;
        });

        $start = microtime(true);
        $this->actingAs($ceo)
            ->postJson(route('process.add-note', ['id' => $proposal->id]), ['note' => 'Nota interna.'])
            ->assertOk();

        $this->assertNotNull($handledAt);
        $this->assertLessThan(1.0, $handledAt - $start, 'a gravação da nota esperou pelo email');
        $this->assertSame(1, $this->transport->calls, 'o email à gestão saiu (depois da resposta)');
        $this->assertGreaterThanOrEqual($handledAt, $this->transport->startedAt[0], 'o envio começou antes de a resposta estar pronta');
        $this->assertSame((string) strlen($handledResponse->getContent()), $handledResponse->headers->get('Content-Length'));
        $this->assertSame('close', $handledResponse->headers->get('Connection'));

        $this->assertSame(1, \App\Models\ProcessNote::where('proposal_id', $proposal->id)->count());
        $this->assertSame(1, $gc->notifications()->count(), 'um só sino por nota');
        $this->assertSame(\App\Notifications\ProcessNoteAddedNotification::class, $gc->notifications()->first()->type);
    }

    /** Com o disjuntor armado a nota grava-se na mesma, e o sino também. */
    public function test_breaker_armed_an_internal_note_still_saves_with_its_bell(): void
    {
        $this->seedType('process_note_added', ['recipient_type' => 'roles', 'recipient_roles' => ['CreditManager'], 'user_related_field' => null]);
        $proposal = $this->makeProposal('Documentos Aprovados');
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        MailCircuitBreaker::trip(new TransportException('Connection to "x" timed out.'));

        $this->actingAs($ceo)
            ->postJson(route('process.add-note', ['id' => $proposal->id]), ['note' => 'Nota interna.'])
            ->assertOk();

        $this->assertSame(0, $this->transport->calls);
        $this->assertSame(1, \App\Models\ProcessNote::where('proposal_id', $proposal->id)->count());
        $this->assertSame(1, $gc->notifications()->count(), 'o sininho foi criado');
    }

    /**
     * An \Error in the managed copy (not a mail failure: a bug) must not take
     * the LF-332 bell down with it — both run in the same after-response job.
     */
    public function test_an_error_in_the_managed_copy_still_delivers_the_owner_bell(): void
    {
        $this->seedType('process_note_added', ['recipient_type' => 'roles', 'recipient_roles' => ['CreditManager'], 'user_related_field' => null]);
        $proposal = $this->makeProposal('Documentos Aprovados');
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal->forceFill(['creator_id' => $gc->id, 'assigned_id' => $gc->id])->save();

        // Only after the response: the request itself also reads the type (isEnabled).
        $responded = false;
        Event::listen(RequestHandled::class, function () use (&$responded) {
            $responded = true;
        });
        Event::listen('eloquent.retrieved: ' . EmailNotificationType::class, function () use (&$responded) {
            if ($responded) {
                throw new \Error('bug in the managed copy');
            }
        });

        $this->actingAs($ceo)
            ->postJson(route('process.add-note', ['id' => $proposal->id]), ['note' => 'Nota interna.'])
            ->assertOk();

        $this->assertSame(1, \App\Models\ProcessNote::where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, $this->transport->calls);
        $this->assertSame(1, $gc->notifications()->count(), 'o sino LF-332 do responsável chegou');
        $this->assertSame(\App\Notifications\ProcessNoteSiteAlertNotification::class, $gc->notifications()->first()->type);
    }

    /**
     * Os terminating() acumulam-se num processo que serve vários pedidos: o
     * aviso de um pedido não pode voltar a sair no terminate do seguinte.
     */
    public function test_each_stage_change_sends_its_internal_notice_once(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->seedType('funding_stage_changed', ['recipient_type' => 'roles', 'recipient_roles' => ['CEO'], 'user_related_field' => null]);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal('Documentos Aprovados');
        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');

        $this->actingAs($gc)->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])->assertOk();
        $this->actingAs($gc)->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação de Bancos Enviada'])->assertOk();

        \Illuminate\Support\Facades\Notification::assertSentToTimes($ceo, \App\Notifications\FundingStageChangedNotification::class, 2);
    }

    public function test_half_open_only_one_send_probes_the_server(): void
    {
        MailCircuitBreaker::trip(new TransportException('Connection to "x" timed out.'));
        $this->travel(61)->seconds();
        $this->assertFalse(MailCircuitBreaker::isDown());
        $this->assertTrue(MailCircuitBreaker::recovering());

        $second = null;
        $this->transport->during = function () use (&$second) {
            try {
                Mail::raw('b', fn ($m) => $m->to('b@example.invalid'));
                $second = 'sent';
            } catch (MailServerUnavailable $e) {
                $second = $e->getMessage();
            }
        };

        Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));

        $this->assertSame(1, $this->transport->calls, 'só a prova tentou ligar');
        $this->assertSame(MailCircuitBreaker::REASON, $second);
        $this->assertFalse(MailCircuitBreaker::recovering(), 'a prova passou: sai do meio-aberto');
        $this->assertNull(\App\Support\MailGuardStore::cache()->get(MailCircuitBreaker::PROBE_KEY));

        Mail::raw('c', fn ($m) => $m->to('c@example.invalid'));
        $this->assertSame(2, $this->transport->calls);
    }

    public function test_a_failed_probe_rearms_and_releases_the_lock(): void
    {
        MailCircuitBreaker::trip(new TransportException('Connection to "x" timed out.'));
        $this->travel(61)->seconds();

        $this->transport->mode = 'timeout';
        try {
            Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));
        } catch (TransportException) {
        }

        $this->assertSame(1, $this->transport->calls);
        $this->assertTrue(MailCircuitBreaker::isDown());
        $this->assertTrue(MailCircuitBreaker::recovering());
        $this->assertNull(\App\Support\MailGuardStore::cache()->get(MailCircuitBreaker::PROBE_KEY));
    }

    /** Sem falha recente não há cadeado: dois envios ao mesmo tempo tentam os dois. */
    public function test_in_normal_operation_sends_are_never_serialized(): void
    {
        $second = null;
        $this->transport->during = function () use (&$second) {
            Mail::raw('b', fn ($m) => $m->to('b@example.invalid'));
            $second = 'sent';
        };

        Mail::raw('a', fn ($m) => $m->to('a@example.invalid'));

        $this->assertSame(2, $this->transport->calls);
        $this->assertSame('sent', $second);
    }

    /** O sininho não se perde quando o email falha, e o envio conta como falhado. */
    public function test_breaker_armed_the_bell_is_still_created(): void
    {
        $this->seedType('funding_stage_changed', ['recipient_type' => 'roles', 'recipient_roles' => ['CEO'], 'user_related_field' => null]);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal('Documentos Aprovados');

        MailCircuitBreaker::trip(new TransportException('Connection to "x" timed out.'));

        $ok = EmailNotificationService::send('funding_stage_changed', [
            'old_stage' => 'Documentos Aprovados',
            'new_stage' => 'Simulação banco',
            'proposal_id' => $proposal->id,
            'proposal_number' => $proposal->number,
            'client_name' => 'Cliente Teste',
        ], $proposal);

        $this->assertFalse($ok, 'o email não saiu: o envio conta como falhado');
        $this->assertSame(0, $this->transport->calls);
        $this->assertSame(1, $ceo->notifications()->count(), 'o sininho foi criado');
    }
}
