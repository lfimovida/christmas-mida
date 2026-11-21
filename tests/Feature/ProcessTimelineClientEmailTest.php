<?php

namespace Tests\Feature;

use App\Mail\ProcessClientEmailMail;
use App\Models\AccountHolder;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailLink;
use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\ProcessClientEmailService;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * LF-1469 — a comunicação do processo unificada.
 *
 *  - «Enviar email» ao cliente sai pela caixa de quem envia quando ela está
 *    ligada (SMTP dela, fio dela, cópia nos Enviados) e pela plataforma
 *    quando não está; os dois caminhos passam pelo interruptor de Definições
 *    de Email e acabam numa entrada da timeline;
 *  - «Emails» = fios da caixa + emails enviados ao cliente por uma pessoa +
 *    respostas do cliente pelo link (decisões 3 e 4); «Automáticos» só o
 *    sistema;
 *  - cada entrada diz quem enviou e por onde; o filtro de pessoa usa-o.
 *
 * Nunca há caixas reais: FakeSmtpMailerFactory (SMTP em memória) e
 * FakeMailboxConnector (IMAP em memória).
 */
class ProcessTimelineClientEmailTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private User $gc;
    private User $consultant;
    private FakeSmtpMailerFactory $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpProcessEmail();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        Storage::fake('private');
        Mail::fake();
        Notification::fake();
        config(['process_email.smtp.host' => 'smtp.caixa.test']);

        $this->smtp = new FakeSmtpMailerFactory();
        $this->app->instance(SmtpMailerFactory::class, $this->smtp);

        $this->gc = $this->staff('CreditTeamManager', 'gc.ana@lfimovida.pt');
        $this->consultant = $this->staff('Consultant', 'consultor.rui@lfimovida.pt');
        $this->consultant->forceFill(['is_interno' => true])->save();
    }

    /** Processo com dois titulares, consentimento de ambos, GC atribuída. */
    private function process(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->consultant->id,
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

    private function send(User $as, Proposal $p, array $over = [])
    {
        return $this->actingAs($as)->postJson(route('process.client-email.send', ['id' => $p->id]), $over + [
            'to'      => ['holder1', 'holder2'],
            'subject' => "Processo nº {$p->number} — Abertura de conta",
            'body'    => 'Segue o formulário de abertura de conta para assinar.',
        ]);
    }

    private function tl(User $as, Proposal $p, array $query = [])
    {
        return $this->actingAs($as)->getJson(route('process.timeline', ['processId' => $p->id]) . ($query ? '?' . http_build_query($query) : ''))->assertOk();
    }

    /** O filtro «Emails» do ecrã: as fontes que o servidor diz que ele junta. */
    private function emailsChip(User $as, Proposal $p, array $query = [])
    {
        $sources = collect($this->tl($as, $p)->json('chips'))->firstWhere('key', 'email')['sources'] ?? [];
        $this->assertNotEmpty($sources, 'o filtro «Emails» existe para ' . $as->email);

        return $this->tl($as, $p, $query + ['sources' => $sources]);
    }

    private function disableType(string $key): void
    {
        $type = EmailNotificationType::where('key', $key)->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);
    }

    // ------------------------------------------------------------------
    // Sem caixa: pela plataforma, uma entrada em «Emails»
    // ------------------------------------------------------------------

    public function test_without_a_mailbox_it_goes_through_the_platform_and_shows_once_under_emails(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'platform']);

        Mail::assertSent(ProcessClientEmailMail::class, 2);
        $this->assertSame([], $this->smtp->made, 'sem caixa ligada nada passa pelo SMTP de uma caixa');
        $email = ProcessClientEmail::sole();
        $this->assertSame(ProcessClientEmail::VIA_PLATFORM, $email->sent_via);
        $this->assertSame('gc.ana@lfimovida.pt', $email->sent_from);

        // «Emails»: UMA entrada do envio (não uma por titular), com quem e por onde.
        $items = $this->emailsChip($this->gc, $p)->json('items');
        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame('client_email:' . $email->id, $item['key']);
        $this->assertSame($this->gc->name, $item['author']['name']);
        $this->assertSame('platform', $item['channel']['kind']);
        $this->assertStringContainsString('em nome de', $item['channel']['label']);
        $this->assertStringContainsString('gc.ana@lfimovida.pt', $item['channel']['label']);
        $this->assertCount(2, $item['meta']['links']);
        $this->assertSame('open', $item['meta']['links'][0]['state']);

        // «Automáticos» já não o tem (as linhas de «Emails enviados» continuam a existir).
        $this->assertSame(2, ProposalEmailLog::where('email_type_key', ProcessClientEmailService::TYPE_KEY)->count());
        $platform = $this->tl($this->gc, $p, ['sources' => ['platform']]);
        $this->assertSame(0, $platform->json('counts.platform'));
        $this->assertSame([], $platform->json('items'));
    }

    public function test_the_consultant_sees_the_client_email_under_emails_but_not_the_mailbox_threads(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p)->assertOk();
        ProcessEmail::create([
            'proposal_id' => $p->id, 'user_id' => $this->gc->id, 'direction' => 'in', 'message_id' => 'banco@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('banco@x.test'), 'from_email' => 'gestor@bpi.test',
            'to' => [['email' => $this->gc->email, 'name' => null]], 'subject' => 'Re: FINE', 'body_text' => 'Segue a FINE',
            'matched_by' => 'token', 'bank_name' => 'BPI', 'sent_at' => now(),
        ]);

        // Controlo vivo: a gestora vê os dois.
        $this->assertEqualsCanonicalizing(['client_email', 'email'], array_column($this->emailsChip($this->gc, $p)->json('items'), 'source'));

        $chips = collect($this->tl($this->consultant, $p)->json('chips'))->keyBy('key');
        $this->assertSame(['client_email', 'client_reply'], $chips['email']['sources']);
        $items = $this->emailsChip($this->consultant, $p)->json('items');
        $this->assertSame(['client_email'], array_column($items, 'source'));
        // Pedir a fonte da caixa à mão não dá nada a quem não a vê.
        $this->assertSame([], $this->tl($this->consultant, $p, ['sources' => ['email']])->json('items'));
    }

    public function test_the_people_filter_finds_the_person_who_sent_the_client_email(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p)->assertOk();

        $people = $this->tl($this->gc, $p)->json('people');
        $this->assertContains($this->gc->id, array_column($people, 'id'));

        $mine = $this->tl($this->gc, $p, ['person' => $this->gc->id])->json('items');
        $this->assertSame(['client_email'], array_column($mine, 'source'));
        $this->assertSame([], $this->tl($this->gc, $p, ['person' => $this->consultant->id])->json('items'));
    }

    public function test_who_cannot_write_to_the_client_gets_a_preview_only_and_never_the_smtp_error(): void
    {
        $p = $this->process();
        $long = 'Olá Joana. ' . str_repeat('Texto longo da mensagem ao cliente. ', 30) . 'FIM-SEGREDO';
        $this->send($this->gc, $p, ['to' => ['holder1'], 'body' => $long])->assertOk();
        ProcessClientEmail::create([
            'proposal_id' => $p->id, 'user_id' => $this->gc->id, 'subject' => 'Falhado', 'body' => 'x',
            'recipients' => [], 'status' => ProcessClientEmail::STATUS_FAILED,
            'error' => '550 <joana.martins@cliente.test> mailbox unavailable', 'created_at' => now(),
        ]);
        $ops = $this->staff('OperationsDirector', 'ops@lfimovida.pt');
        // Premissa: a direção de operações vê o processo mas não escreve ao cliente.
        $this->actingAs($ops)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertForbidden();

        // Controlo vivo: a gestora atribuída lê tudo, com o erro do envio falhado.
        $mine = collect($this->emailsChip($this->gc, $p)->json('items'))->keyBy('title');
        $this->assertSame($long, $mine["Processo nº {$p->number} — Abertura de conta"]['body']);
        $this->assertStringContainsString('550', (string) $mine['Falhado']['meta']['error']);
        $this->assertTrue($mine["Processo nº {$p->number} — Abertura de conta"]['meta']['can_reply']);
        $this->assertCount(1, $this->tl($this->gc, $p, ['q' => 'FIM-SEGREDO'])->json('items'));

        $theirs = collect($this->emailsChip($ops, $p)->json('items'))->keyBy('title');
        $sent = $theirs["Processo nº {$p->number} — Abertura de conta"];
        // Âncora positiva: é a entrada do envio, com o começo do texto…
        $this->assertSame('client_email', $sent['source']);
        $this->assertStringStartsWith('Olá Joana.', $sent['body']);
        // …mas só a pré-visualização: nem o fim do texto, nem o erro, nem «Responder».
        $this->assertLessThanOrEqual(203, mb_strlen($sent['body']));
        $this->assertStringNotContainsString('FIM-SEGREDO', json_encode($theirs->all(), JSON_UNESCAPED_UNICODE));
        $this->assertNull($theirs['Falhado']['meta']['error']);
        $this->assertStringNotContainsString('550', json_encode($theirs->all()));
        $this->assertFalse($sent['meta']['can_reply']);
        // A pesquisa não adivinha o texto que ele não vê.
        $this->assertSame([], $this->tl($ops, $p, ['q' => 'FIM-SEGREDO'])->json('items'));
    }

    public function test_a_reply_with_several_files_is_one_entry_across_pages_and_counts_once(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1']])->assertOk();
        $token = ProcessClientEmailLink::latest('id')->value('token');
        auth()->logout();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [
            UploadedFile::fake()->createWithContent('a.pdf', $this->pdfBytes('A')),
            UploadedFile::fake()->createWithContent('b.pdf', $this->pdfBytes('B')),
            UploadedFile::fake()->createWithContent('c.pdf', $this->pdfBytes('C')),
        ]])->assertSessionHasNoErrors();

        $first = $this->emailsChip($this->gc, $p);
        $this->assertSame(1, $first->json('counts.client_reply'), 'uma entrada, não três ficheiros');

        // Página a página (1 entrada por página): a resposta aparece UMA vez, com os três.
        $sources = collect($first->json('chips'))->firstWhere('key', 'email')['sources'];
        $walked = [];
        $cursor = null;
        $pages = 0;
        do {
            $r = $this->tl($this->gc, $p, array_filter(['sources' => $sources, 'limit' => 1, 'cursor' => $cursor]));
            $walked = array_merge($walked, $r->json('items'));
            $cursor = $r->json('next_cursor');
        } while ($cursor && ++$pages < 10);
        $this->assertSame(['client_reply', 'client_email'], array_column($walked, 'source'));
        $this->assertCount(3, $walked[0]['meta']['documents']);
    }

    /**
     * LF-100659 — o envio de uma resposta pode passar a fronteira de um segundo
     * entre ficheiros (cifrar e escrever ficheiros grandes). Continua a ser UMA
     * resposta: o relógio avança 2 s a cada Document criado e a cronologia
     * mostra uma entrada, com os três ficheiros e o mesmo instante.
     */
    public function test_a_reply_whose_files_cross_a_second_boundary_is_still_one_entry(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1']])->assertOk();
        $token = ProcessClientEmailLink::latest('id')->value('token');
        auth()->logout();

        $this->travelTo(now()->startOfSecond());
        $start = now();
        \App\Models\Document::creating(function ($doc) {
            if ($doc->document_type === 'client_signed_reply') {
                $this->travel(2)->seconds();
            }
        });

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [
            UploadedFile::fake()->createWithContent('a.pdf', $this->pdfBytes('A')),
            UploadedFile::fake()->createWithContent('b.pdf', $this->pdfBytes('B')),
            UploadedFile::fake()->createWithContent('c.pdf', $this->pdfBytes('C')),
        ]])->assertSessionHasNoErrors();

        // O relógio andou mesmo durante o envio (o teste não é vazio).
        $this->assertGreaterThanOrEqual(6, $start->diffInSeconds(now()));
        $stamps = \App\Models\ProcessClientEmailAttachment::where('proposal_id', $p->id)
            ->where('source', \App\Models\ProcessClientEmailAttachment::SOURCE_REPLY)
            ->pluck('created_at')->map(fn ($c) => $c->format('Y-m-d H:i:s'))->unique()->values();
        $this->assertCount(1, $stamps, 'os três ficheiros têm o mesmo instante');
        $this->assertSame($start->format('Y-m-d H:i:s'), $stamps[0]);

        $chip = $this->emailsChip($this->gc, $p);
        $this->assertSame(1, $chip->json('counts.client_reply'), 'uma resposta, não duas');
        $sources = collect($chip->json('chips'))->firstWhere('key', 'email')['sources'];
        $items = collect($this->tl($this->gc, $p, ['sources' => $sources])->json('items'));
        $replies = $items->where('source', 'client_reply')->values();
        $this->assertCount(1, $replies);
        $this->assertCount(3, $replies[0]['meta']['documents']);
    }

    // ------------------------------------------------------------------
    // Com caixa: pelo SMTP dela, no fio dela, nos Enviados dela
    // ------------------------------------------------------------------

    public function test_with_a_connected_mailbox_it_goes_through_her_smtp_lands_in_her_thread_and_shows_once(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');

        $this->send($this->gc, $p, ['cc_consultant' => true])->assertOk()
            ->assertJson(['via' => 'mailbox', 'message' => 'Email enviado ao cliente pela tua caixa de email.']);

        // Pelo SMTP dela, com as credenciais dela; nada pelo da plataforma.
        Mail::assertNothingSent();
        $this->assertSame([['email' => 'gc.ana@lfimovida.pt', 'password' => 'Segredo123']], $this->smtp->made);
        $sent = $this->smtp->sent();
        $this->assertCount(3, $sent, 'dois titulares + a cópia ao consultor');
        foreach ($sent as $message) {
            $this->assertSame('gc.ana@lfimovida.pt', $message->getOriginalMessage()->getFrom()[0]->getAddress());
        }

        $email = ProcessClientEmail::sole();
        $this->assertSame(ProcessClientEmail::VIA_MAILBOX, $email->sent_via);
        $this->assertSame('gc.ana@lfimovida.pt', $email->sent_from);

        // No fio dela: um process_emails «out» por email que saiu, com o
        // Message-ID desse email (é por ele que a resposta volta ao processo).
        $linkIds = ProcessClientEmailLink::where('process_client_email_id', $email->id)->pluck('message_id')->all();
        $recorded = ProcessEmail::where('proposal_id', $p->id)->where('user_id', $this->gc->id)->where('direction', 'out')->pluck('message_id')->all();
        $this->assertEqualsCanonicalizing(array_merge($linkIds, [$email->message_id]), $recorded);

        // E nos Enviados dela, depois de a resposta sair (o terminate do pedido).
        $this->assertCount(3, $this->imap->appended);
        $this->assertSame('Sent', $this->imap->appended[0]['folder']);

        // A timeline mostra o envio UMA vez: a entrada do envio, não as cópias do fio.
        $items = $this->emailsChip($this->gc, $p)->json('items');
        $this->assertSame(['client_email:' . $email->id], array_column($items, 'key'));
        $this->assertSame('mailbox', $items[0]['channel']['kind']);
        $this->assertStringContainsString('caixa de email de', $items[0]['channel']['label']);
    }

    /**
     * A caixa dela com um SMTP de guião: cada envio consome o próximo passo —
     * null = sai (fica em $sent), uma exceção = o transporte lança-a. Os
     * códigos são os que o Symfony põe (UnexpectedResponseException leva o
     * código da resposta; a falha do handleAuth, 535).
     *
     * @param  array<int, \Throwable|null>  $plan
     */
    private function scriptedMailbox(array $plan): object
    {
        $factory = new class($plan) extends SmtpMailerFactory {
            public array $sent = [];

            public function __construct(public array $plan)
            {
            }

            public function make(string $email, string $password): MailerContract
            {
                $factory = $this;
                $transport = new class($factory) extends AbstractTransport {
                    public function __construct(private object $factory)
                    {
                        parent::__construct();
                    }

                    protected function doSend(SentMessage $message): void
                    {
                        $step = array_shift($this->factory->plan);
                        if ($step instanceof \Throwable) {
                            throw $step;
                        }
                        $this->factory->sent[] = $message;
                    }

                    public function __toString(): string
                    {
                        return 'guiao://caixa';
                    }
                };

                return new \Illuminate\Mail\Mailer('caixa', app('view'), $transport, app('events'));
            }
        };
        $this->app->instance(SmtpMailerFactory::class, $factory);

        return $factory;
    }

    private static function authRefused(): TransportException
    {
        return new TransportException('Failed to authenticate on SMTP server with username "gc.ana@lfimovida.pt" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Error: authentication failed".".', 535);
    }

    public function test_a_mailbox_that_refuses_the_password_falls_back_to_the_platform_once(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        $box = $this->scriptedMailbox([self::authRefused(), self::authRefused()]);

        $res = $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'platform']);
        $this->assertStringContainsString('recusou a palavra-passe', (string) $res->json('warning'));
        $this->assertStringContainsString('pela plataforma para Joana Martins e Pedro Martins', (string) $res->json('warning'));
        // Os dois titulares receberam UMA vez, pela plataforma; a caixa só foi
        // tentada no primeiro (depois da recusa, já nem se tenta).
        Mail::assertSent(ProcessClientEmailMail::class, 2);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo('joana.martins@cliente.test'));
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo('pedro.martins@cliente.test'));
        $this->assertCount(1, $box->plan, 'a caixa foi tentada uma vez');
        $this->assertSame([], $box->sent);
        $this->assertSame(ProcessClientEmail::VIA_PLATFORM, ProcessClientEmail::sole()->sent_via);
        $this->assertSame(0, ProcessEmail::count(), 'nada saiu pela caixa: nada no fio dela');
        $this->assertSame([], $this->imap->appended);
    }

    /**
     * LF-100521 (review round 2, MED-1): her mailbox's login was not even
     * tried (the guard's cap, or the server busy with other logins): nothing
     * went out, so the email goes by the platform, as after a refused password.
     */
    public function test_a_mailbox_login_the_guard_did_not_try_falls_back_to_the_platform(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        $box = $this->scriptedMailbox([new \App\Mail\Transport\MailLoginsExhausted(), new \App\Mail\Transport\MailLoginsExhausted()]);

        $res = $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'platform']);
        $this->assertStringContainsString('não foi usada (limite de logins no servidor de email nesta hora)', (string) $res->json('warning'));
        $this->assertStringContainsString('pela plataforma para Joana Martins e Pedro Martins', (string) $res->json('warning'));
        $this->assertStringNotContainsString('Volta a ligar a caixa', (string) $res->json('warning'), 'her password was not refused');
        Mail::assertSent(ProcessClientEmailMail::class, 2);
        $this->assertCount(1, $box->plan, 'the mailbox was tried once');
        $this->assertSame(ProcessClientEmail::VIA_PLATFORM, ProcessClientEmail::sole()->sent_via);
    }

    /** Validation of #616: «busy» is a few seconds, not the hour; the warning must not send her away for an hour. */
    public function test_a_mailbox_login_skipped_because_the_server_was_busy_says_so_not_the_hour(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        $this->scriptedMailbox([new \App\Mail\Transport\MailLoginsExhausted(busy: true), new \App\Mail\Transport\MailLoginsExhausted(busy: true)]);

        $res = $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'platform']);
        $warning = (string) $res->json('warning');
        $this->assertStringContainsString('não foi usada (servidor de email ocupado; tenta de novo dentro de instantes)', $warning);
        $this->assertStringNotContainsString('nesta hora', $warning);
        $this->assertStringNotContainsString('Volta a ligar a caixa', $warning, 'her password was not refused');
        $this->assertStringContainsString('pela plataforma para Joana Martins e Pedro Martins', $warning);
        Mail::assertSent(ProcessClientEmailMail::class, 2);
    }

    public function test_a_non_auth_mailbox_error_fails_the_send_and_never_falls_back_to_the_platform(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        // A ligação cai depois do DATA: o email pode ter saído. Repetir pela
        // plataforma arriscava o cliente recebê-lo duas vezes.
        $this->scriptedMailbox([
            new TransportException('Connection to "smtp.caixa.test:465" has been closed unexpectedly.'),
            new TransportException('Connection to "smtp.caixa.test:465" has been closed unexpectedly.'),
        ]);

        $res = $this->send($this->gc, $p)->assertStatus(422);
        $this->assertStringContainsString('NÃO foi enviado', $res->json('errors.send.0'));
        Mail::assertNothingSent();
        $this->assertSame(ProcessClientEmail::STATUS_FAILED, ProcessClientEmail::sole()->status);
        // LF-1133: a falha fica visível onde a equipa a procura, uma por titular.
        $this->assertSame(2, ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->count());
    }

    public function test_a_550_whose_text_contains_535_is_not_a_password_refusal(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        // Âncora: o texto tem «535», o código é 550 (o que o Symfony põe na exceção).
        $rcpt = new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <joana.535@cliente.test>: Recipient address rejected".', 550);
        $this->assertStringContainsString('535', $rcpt->getMessage());
        $this->scriptedMailbox([$rcpt, null]);

        $res = $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'mailbox']);
        $this->assertStringNotContainsString('palavra-passe', (string) $res->json('warning'));
        $this->assertStringContainsString('Não saiu para Joana Martins', (string) $res->json('warning'));
        Mail::assertNothingSent();
    }

    public function test_holders_already_sent_by_mailbox_keep_their_sent_copy_when_a_later_one_is_refused(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        $box = $this->scriptedMailbox([null, self::authRefused()]);

        $res = $this->send($this->gc, $p)->assertOk();
        $warning = (string) $res->json('warning');
        $this->assertStringContainsString('saiu pela tua caixa para Joana Martins', $warning);
        $this->assertStringContainsString('pela plataforma para Pedro Martins', $warning);
        // Joana: uma vez, pela caixa (com a cópia nos Enviados e no fio dela); Pedro: uma vez, pela plataforma.
        $this->assertCount(1, $box->sent);
        $this->assertSame('joana.martins@cliente.test', $box->sent[0]->getEnvelope()->getRecipients()[0]->getAddress());
        Mail::assertSent(ProcessClientEmailMail::class, 1);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo('pedro.martins@cliente.test'));
        $this->assertCount(1, $this->imap->appended);
        $this->assertSame(1, ProcessEmail::where('user_id', $this->gc->id)->where('direction', 'out')->count());
    }

    public function test_an_inbound_email_with_a_message_id_equal_to_ours_is_never_hidden(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc, 'Segredo123');
        $this->send($this->gc, $p, ['to' => ['holder1']])->assertOk()->assertJson(['via' => 'mailbox']);
        $linkId = ProcessClientEmailLink::sole()->message_id;
        // Um recebido (na caixa de outra pessoa) com o nosso Message-ID forjado.
        $other = $this->staff('CreditManager', 'cm@lfimovida.pt');
        $forged = ProcessEmail::create([
            'proposal_id' => $p->id, 'user_id' => $other->id, 'direction' => 'in', 'message_id' => $linkId,
            'message_id_hash' => ProcessEmail::hashMessageId($linkId), 'from_email' => 'x@fora.test',
            'to' => [['email' => $other->email, 'name' => null]], 'subject' => 'Forjado', 'body_text' => 'olá',
            'matched_by' => 'token', 'sent_at' => now(),
        ]);

        $items = collect($this->emailsChip($this->gc, $p)->json('items'));
        // A cópia DELA continua escondida (uma entrada do envio)…
        $this->assertSame(1, $items->where('source', 'client_email')->count());
        $this->assertSame(['email:' . $forged->id], $items->where('source', 'email')->pluck('key')->values()->all());
    }

    public function test_the_emails_chip_count_matches_the_entries_shown(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1']])->assertOk();
        $token = ProcessClientEmailLink::latest('id')->value('token');
        auth()->logout();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [
            UploadedFile::fake()->createWithContent('a.pdf', $this->pdfBytes('A')),
            UploadedFile::fake()->createWithContent('b.pdf', $this->pdfBytes('B')),
        ]])->assertSessionHasNoErrors();

        $r = $this->emailsChip($this->gc, $p);
        $chip = collect($r->json('chips'))->firstWhere('key', 'email');
        // O número do filtro (soma das suas fontes, visibleChips) = entradas desenhadas.
        $count = array_sum(array_map(fn ($s) => (int) $r->json("counts.$s"), $chip['sources']));
        $this->assertSame(2, count($r->json('items')), 'o envio e UMA resposta com dois ficheiros');
        $this->assertSame(count($r->json('items')), $count);
    }

    public function test_the_mailbox_switch_off_in_email_settings_sends_through_the_platform(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);
        $this->disableType('process_email_reply');

        $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'platform']);
        $this->assertSame([], $this->smtp->made);
        Mail::assertSent(ProcessClientEmailMail::class, 2);
    }

    public function test_the_client_email_type_off_refuses_on_both_paths(): void
    {
        $p = $this->process();
        $this->connectMailbox($this->gc);
        $this->disableType(ProcessClientEmailService::TYPE_KEY);

        $res = $this->send($this->gc, $p)->assertStatus(422);
        $this->assertStringContainsString('Definições de Email', $res->json('errors.send.0'));
        Mail::assertNothingSent();
        $this->assertSame([], $this->smtp->made, 'a caixa também respeita o interruptor do tipo');
        $this->assertSame(0, ProcessClientEmail::count());

        // Controlo vivo: com o tipo ligado, a mesma pessoa envia pela caixa.
        EmailNotificationSetting::query()->update(['is_enabled' => true]);
        $this->send($this->gc, $p)->assertOk()->assertJson(['via' => 'mailbox']);
    }

    public function test_the_composer_state_says_which_mailbox_it_will_use(): void
    {
        $p = $this->process();
        $this->assertNull($this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json('mailbox'));

        $this->connectMailbox($this->gc);
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame('gc.ana@lfimovida.pt', $state['mailbox']['address']);
        $this->assertArrayNotHasKey('password', $state['mailbox']);
    }

    // ------------------------------------------------------------------
    // Ronda 4 (André, 07/10): «Enviar email» também escreve aos bancos do processo
    // ------------------------------------------------------------------

    /** O BPI é deste processo (já lhe foi enviado); a CGD está no cadastro mas não. */
    private function banks(Proposal $p): array
    {
        // «Crédito Pessoal» só chega ao Novo Banco (BankEligibility, LF-267): aqui um produto aberto.
        FundingProposal::where('proposal_id', $p->id)->update(['financing_type' => 'Crédito Habitação']);
        $bpi = \App\Models\BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi.test', 'gestor_nome' => 'Gestor BPI']);
        $cgd = \App\Models\BankContact::updateOrCreate(['bank_name' => 'CGD'], ['email' => 'gestor@cgd.test']);
        ProposalEmailLog::create([
            'proposal_id' => $p->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'gestor@bpi.test',
            'recipient_name' => 'BPI', 'subject' => 'Documentação', 'context' => [], 'sent_at' => now()->subDay(),
        ]);

        return [$bpi, $cgd];
    }

    public function test_bank_only_send_carries_the_token_has_no_reply_link_and_says_ao_banco(): void
    {
        $p = $this->process();
        [$bpi] = $this->banks($p);

        $this->send($this->gc, $p, ['to' => [], 'banks' => [$bpi->id]])->assertOk()->assertJson(['via' => 'platform']);

        Mail::assertSent(ProcessClientEmailMail::class, 1);
        $token = \App\Services\BankEmailCorrelation::token($p);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo('gestor@bpi.test')
            && str_contains($m->subjectLine, $token)
            && $m->replyUrl === null
            && ! str_contains($m->render(), '/resposta/'));
        // Nenhum link de resposta sem login.
        $this->assertSame(0, ProcessClientEmailLink::whereNotNull('token')->count());
        // O registo leva o Message-ID (a resposta do banco por email volta ao processo).
        $log = ProposalEmailLog::where('email_type_key', ProcessClientEmailService::TYPE_KEY)->sole();
        $this->assertSame('gestor@bpi.test', $log->recipient_email);
        $this->assertNotNull($log->message_id);
        $this->assertStringContainsString($token, $log->subject);

        $item = collect($this->emailsChip($this->gc, $p)->json('items'))->firstWhere('source', 'client_email');
        $this->assertStringContainsString('ao banco BPI', $item['channel']['label']);
        $this->assertSame([], $item['meta']['links'], 'um banco não tem link de resposta');
    }

    /** LF-1755: the bank's L&F number goes in the subject, right after the token (log too). */
    public function test_a_bank_send_quotes_the_banks_lf_number_in_the_subject(): void
    {
        $p = $this->process();
        [$bpi] = $this->banks($p);
        $bpi->forceFill(['lf_internal_number' => 'LFN-31'])->save();

        $this->send($this->gc, $p, ['to' => [], 'banks' => [$bpi->id]])->assertOk();

        $token = \App\Services\BankEmailCorrelation::token($p);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo('gestor@bpi.test')
            && str_starts_with($m->subjectLine, $token.' Nº L&F LFN-31'));
        $log = ProposalEmailLog::where('email_type_key', ProcessClientEmailService::TYPE_KEY)->sole();
        $this->assertStringContainsString('Nº L&F LFN-31', $log->subject);
    }

    public function test_holders_and_a_bank_together_each_get_their_own_email(): void
    {
        $p = $this->process();
        [$bpi] = $this->banks($p);
        $this->connectMailbox($this->gc, 'Segredo123');

        $this->send($this->gc, $p, ['to' => ['holder1'], 'banks' => [$bpi->id]])->assertOk()->assertJson(['via' => 'mailbox']);

        $sent = $this->smtp->sent();
        $this->assertCount(2, $sent);
        $token = \App\Services\BankEmailCorrelation::token($p);
        $byTo = collect($sent)->keyBy(fn ($m) => $m->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertStringContainsString($token, $byTo['gestor@bpi.test']->getOriginalMessage()->getSubject());
        $this->assertStringNotContainsString('/resposta/', $byTo['gestor@bpi.test']->toString());
        $this->assertStringContainsString('/resposta/', $byTo['joana.martins@cliente.test']->toString());
        // Um link de resposta: o do titular.
        $this->assertSame(1, ProcessClientEmailLink::whereNotNull('token')->count());
        // Os dois ficam no fio dela e a timeline mostra o envio UMA vez.
        $this->assertSame(2, ProcessEmail::where('direction', 'out')->count());
        $items = $this->emailsChip($this->gc, $p)->json('items');
        $this->assertSame(['client_email'], array_column($items, 'source'));
        $this->assertStringContainsString('ao banco BPI', $items[0]['channel']['label']);
    }

    public function test_a_bank_that_is_not_of_this_process_is_refused(): void
    {
        $p = $this->process();
        [, $cgd] = $this->banks($p);

        $this->send($this->gc, $p, ['to' => [], 'banks' => [$cgd->id]])->assertStatus(422)->assertJsonValidationErrors('banks');
        Mail::assertNothingSent();
        $this->send($this->gc, $p, ['to' => []])->assertStatus(422)->assertJsonValidationErrors('to');
    }

    public function test_only_who_may_send_to_the_banks_sees_and_writes_to_them(): void
    {
        $p = $this->process();
        [$bpi] = $this->banks($p);

        // Controlo vivo: a gestora atribuída vê o BPI (e não a CGD).
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame(['BPI'], array_column($state['banks'], 'bank_name'));

        // O consultor escreve ao cliente mas não «envia aos bancos».
        $state = $this->actingAs($this->consultant)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertNotNull($state['recipients']['holder1'], 'o consultor escreve ao cliente');
        $this->assertSame([], $state['banks']);
        $this->send($this->consultant, $p, ['to' => ['holder1'], 'banks' => [$bpi->id]])->assertForbidden();
        Mail::assertNothingSent();
        $this->send($this->consultant, $p, ['to' => ['holder1']])->assertOk();

        // Outra Gestora, fora do processo, não chega sequer ao compositor.
        $other = $this->staff('CreditTeamManager', 'gc.outra@lfimovida.pt');
        $this->send($other, $p, ['to' => [], 'banks' => [$bpi->id]])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // A resposta do cliente pelo link (decisão 4)
    // ------------------------------------------------------------------

    public function test_the_signed_reply_through_the_link_shows_under_emails_with_its_documents(): void
    {
        $p = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1']])->assertOk();
        $token = ProcessClientEmailLink::latest('id')->value('token');

        auth()->logout();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), [
            'files' => [
                UploadedFile::fake()->createWithContent('assinado-1.pdf', $this->pdfBytes('A')),
                UploadedFile::fake()->createWithContent('assinado-2.pdf', $this->pdfBytes('B')),
            ],
        ])->assertSessionHasNoErrors();

        // A linha do histórico mantém-se.
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $p->id)->where('description', 'like', '%respondeu ao email%')->exists());

        $items = collect($this->emailsChip($this->gc, $p)->json('items'));
        $reply = $items->firstWhere('source', 'client_reply');
        $this->assertNotNull($reply, 'a resposta está em «Emails»');
        $this->assertSame('in', $reply['direction']);
        $this->assertSame('Joana Martins', $reply['author']['name']);
        $this->assertSame('reply_link', $reply['channel']['kind']);
        // Os dois ficheiros do mesmo envio numa só entrada, cada um com o seu link.
        $this->assertSame(1, $items->where('source', 'client_reply')->count());
        $this->assertCount(2, $reply['meta']['documents']);
        foreach ($reply['meta']['documents'] as $doc) {
            $this->assertNotNull($doc['view_url']);
            $this->assertSame('pending', $doc['review_status']);
        }
        // E o envio a que responde está lá também.
        $this->assertNotNull($items->firstWhere('source', 'client_email'));
    }
}
