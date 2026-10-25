<?php

namespace Tests\Feature;

use App\Mail\ProcessClientEmailMail;
use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailLink;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\SmtpMailerFactory;
use App\Support\MailCircuitBreaker;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100510 — the managers' own SMTP (Mail::build, LF-100372) goes through
 * the mail circuit breaker too, keyed by HER host: with that server down an
 * email to several holders and banks connects once, not once per recipient,
 * the next sends do not connect for a minute, and the platform's mailer
 * (the global `mail:down`) is untouched.
 *
 * The real transport stack is built (breaker -> login guard -> Esmtp) and
 * only the socket is replaced: no network, no mail host.
 */
class ManagerSmtpBreakerTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const HOST = 'smtp.caixa.test';

    private User $gc;

    /** @var array<int, FakeSmtpStream> one per mailer built */
    private array $servers = [];

    /** 'down' = every connection is refused; 'refuse_auth' = answers, refuses the password; 'ok'. */
    private string $server = 'down';

    private int $connects = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpProcessEmail();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        Storage::fake('private');
        Mail::fake();
        Notification::fake();
        config([
            'process_email.smtp.host'    => self::HOST,
            'process_email.smtp.port'    => 465,
            'process_email.smtp.timeout' => 1,
        ]);

        $test = $this;
        $this->app->instance(SmtpMailerFactory::class, new class($test) extends SmtpMailerFactory {
            public function __construct(private ManagerSmtpBreakerTest $test)
            {
            }

            public function make(string $email, string $password): Mailer
            {
                $mailer = parent::make($email, $password);
                $this->test->plugSocket($mailer);

                return $mailer;
            }
        });

        $this->gc = $this->staff('CreditTeamManager', 'gc.ana@lfimovida.pt');
    }

    /** Puts a scripted socket under the real SMTP transport of $mailer. */
    public function plugSocket(Mailer $mailer): void
    {
        $transport = $mailer->getSymfonyTransport();
        while (! $transport instanceof SmtpTransport) {
            $transport = $transport->inner();
        }
        $test = $this;
        $stream = $this->server === 'down'
            ? new class($test) extends FakeSmtpStream {
                public function __construct(private ManagerSmtpBreakerTest $test)
                {
                    parent::__construct();
                }

                public function initialize(): void
                {
                    $this->test->connected();

                    throw new TransportException('Connection could not be established with host "ssl://smtp.caixa.test:465": stream_socket_client(): Unable to connect to ssl://smtp.caixa.test:465 (Connection timed out)');
                }
            }
            : new FakeSmtpStream(acceptAuth: $this->server === 'ok');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);
        $this->servers[] = $stream;
    }

    public function connected(): void
    {
        $this->connects++;
    }

    /** A credit process with two holders (consent signed), managed by $this->gc. */
    private function process(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->gc->id,
            'credit_manager_id'  => $this->gc->id,
            'stage'              => 'Banco Selecionado',
            'priority'           => 'media',
            'number'             => (string) random_int(5000, 9999),
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        foreach ([['Joana Martins', true, '245678913'], ['Pedro Martins', false, '245678921']] as [$name, $first, $nif]) {
            $h = new AccountHolder();
            $h->forceFill([
                'funding_proposal_id' => $details->id, 'name' => $name,
                'email' => strtolower(str_replace(' ', '.', $name)) . '@cliente.test',
                'phone_number' => '912345678', 'nif' => $nif, 'first_holder' => $first,
            ])->save();
            $c = new ProposalRgpdConsent();
            $c->forceFill([
                'proposal_id' => $proposal->id, 'account_holder_id' => $h->id, 'client_name' => $name,
                'client_email' => $h->email, 'client_nif' => $nif, 'token' => Str::random(48),
                'sent_at' => now()->subDays(2), 'signed_at' => now()->subDay(),
            ])->save();
        }

        return $proposal->fresh();
    }

    private function send(Proposal $p)
    {
        return $this->actingAs($this->gc)->postJson(route('process.client-email.send', ['id' => $p->id]), [
            'to'      => ['holder1', 'holder2'],
            'subject' => "Processo nº {$p->number} — Abertura de conta",
            'body'    => 'Segue o formulário de abertura de conta para assinar.',
        ]);
    }

    public function test_her_smtp_down_is_tried_once_for_every_holder_and_says_the_server_is_unavailable(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);

        $res = $this->send($p)->assertStatus(422);

        $this->assertSame(1, $this->connects, 'one connection attempt for the whole send, not one per holder');
        $this->assertStringContainsString('NÃO foi enviado', $res->json('errors.send.0'));
        $this->assertStringContainsString(MailCircuitBreaker::REASON, $res->json('errors.send.0'));
        Mail::assertNothingSent();
        $this->assertSame(ProcessClientEmail::STATUS_FAILED, ProcessClientEmail::sole()->status);
        $this->assertSame(2, ProcessClientEmailLink::where('status', ProcessClientEmailLink::STATUS_FAILED)->count());
        // LF-1133: one failure per holder on the process.
        $this->assertSame(2, ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->count());
        $this->assertSame(MailCircuitBreaker::REASON, ProcessClientEmailLink::orderByDesc('id')->first()->error, 'the holder after the failure was not even tried');
    }

    public function test_the_next_send_does_not_connect_while_her_host_is_down_and_one_probe_follows(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);
        $this->send($p)->assertStatus(422);
        $this->assertTrue(MailCircuitBreaker::isDown(self::HOST));

        $this->send($p)->assertStatus(422);
        $this->assertSame(1, $this->connects, 'within the minute the next send does not connect');

        $this->travel(MailCircuitBreaker::DOWN_SECONDS + 1)->seconds();
        $this->server = 'ok';
        $this->send($p)->assertOk()->assertJson(['via' => 'mailbox']);
        $this->assertSame(1, $this->connects, 'the probe found the server up');
        $this->assertFalse(MailCircuitBreaker::isDown(self::HOST));
        $this->assertFalse(MailCircuitBreaker::recovering(self::HOST));
    }

    public function test_her_host_down_never_arms_the_platform_breaker(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);
        $this->send($p)->assertStatus(422);

        $this->assertTrue(MailCircuitBreaker::isDown(self::HOST));
        $this->assertFalse(MailCircuitBreaker::isDown(), 'the platform mailer (mail:down) keeps sending');
        $this->assertFalse(MailCircuitBreaker::recovering());
        $this->assertFalse(MailCircuitBreaker::shouldPostpone(), 'the scheduler is not postponed');
        $this->assertFalse(MailCircuitBreaker::isDown('outro.servidor.test'), 'per host');
    }

    public function test_a_refused_password_on_her_smtp_falls_back_to_the_platform_and_leaves_the_host_breaker_alone(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);
        $this->server = 'refuse_auth';

        $this->send($p)->assertOk()->assertJson(['via' => 'platform']);

        Mail::assertSent(ProcessClientEmailMail::class, 2);
        $this->assertFalse(MailCircuitBreaker::isDown(self::HOST), 'a wrong password of one manager does not stop the others on the host');
        $this->assertFalse(MailCircuitBreaker::isDown());
    }

    /**
     * Review of #730: through the platform, with the global breaker armed by
     * a refused authentication (one hour), the 422 gives the breaker's own
     * reason — not «indisponível… dentro de instantes».
     */
    public function test_through_the_platform_with_the_breaker_armed_by_a_535_the_refusal_gives_that_reason(): void
    {
        $p = $this->process(); // no mailbox: the platform mailer
        // Undo setUp's Mail::fake(): the platform's real (breaker) mail manager.
        $manager = new \App\Mail\BreakerMailManager($this->app);
        $this->app->instance('mail.manager', $manager);
        Mail::swap($manager);
        $transport = new BreakerTestTransport();
        Mail::extend('lf_breaker_test', fn () => $transport);
        config(['mail.mailers.lf_breaker_test' => ['transport' => 'lf_breaker_test'], 'mail.default' => 'lf_breaker_test']);
        Mail::forgetMailers();
        MailCircuitBreaker::tripAuth(new TransportException('Failed to authenticate on SMTP server', 535));

        $message = (string) $this->send($p)->assertStatus(422)->json('errors.send.0');

        $this->assertSame(0, $transport->calls, 'the armed breaker does not connect');
        $this->assertStringContainsString('NÃO foi enviado', $message);
        $this->assertStringContainsString(MailCircuitBreaker::REASON_AUTH, $message);
        $this->assertStringNotContainsString(MailCircuitBreaker::REASON, $message);
        $this->assertStringNotContainsString('dentro de instantes', $message);
    }

    public function test_the_connect_test_does_not_connect_while_her_host_is_down(): void
    {
        MailCircuitBreaker::trip(new TransportException('Connection to "smtp.caixa.test:465" timed out.'), ['host' => self::HOST], self::HOST);

        try {
            app(SmtpMailerFactory::class)->verify('gc.ana@lfimovida.pt', 'Segredo123');
            $this->fail('the host is down');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::CONNECTION, $e->kind);
        }
        $this->assertSame(0, $this->connects);
    }

    public function test_the_connect_test_arms_the_host_breaker_when_the_server_does_not_answer(): void
    {
        try {
            app(SmtpMailerFactory::class)->verify('gc.ana@lfimovida.pt', 'Segredo123');
            $this->fail('the host is down');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::CONNECTION, $e->kind);
        }
        $this->assertSame(1, $this->connects);
        $this->assertTrue(MailCircuitBreaker::isDown(self::HOST));
        $this->assertFalse(MailCircuitBreaker::isDown());
    }
}
