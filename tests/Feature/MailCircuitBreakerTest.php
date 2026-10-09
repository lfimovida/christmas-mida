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
        Cache::forget(MailCircuitBreaker::DOWN_KEY);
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
            Cache::forget(MailCircuitBreaker::DOWN_KEY);
            $this->transport->mode = $mode;
            try {
                Mail::raw('x', fn ($m) => $m->to('a@example.invalid'));
            } catch (TransportException) {
            }
            $this->assertTrue(MailCircuitBreaker::isDown(), "{$mode} devia armar o disjuntor");
        }
    }

    public function test_a_recipient_rejection_or_an_auth_failure_does_not_arm_it(): void
    {
        $this->seedClientType();
        $proposal = $this->makeProposal();

        $this->transport->mode = 'reject_550';
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertFalse(MailCircuitBreaker::isDown(), 'um 5xx a recusar o destinatário é uma resposta do servidor');
        // A recusa fica registada com a mensagem do relay, não com a do disjuntor.
        $failures = ProposalEmailLog::takeRecordedFailures($proposal->id);
        $this->assertStringContainsString('550', $failures[0]['error']);

        $this->transport->mode = 'auth_535';
        $this->assertFalse($this->sendClientEmail($proposal));
        $this->assertFalse(MailCircuitBreaker::isDown(), 'uma autenticação recusada não é o servidor em baixo');

        $this->transport->mode = 'ok';
        $this->assertTrue($this->sendClientEmail($proposal));
        $this->assertSame(3, $this->transport->calls, 'cada envio tentou ligar');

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
        $this->assertNull(Cache::get(MailCircuitBreaker::PROBE_KEY));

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
        $this->assertNull(Cache::get(MailCircuitBreaker::PROBE_KEY));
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
