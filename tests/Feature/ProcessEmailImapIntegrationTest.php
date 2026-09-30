<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\UserMailbox;
use App\Services\ProcessEmail\ImapClient;
use App\Services\ProcessEmail\ImapConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\ProcessEmailSender;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100372 — o IMAP e o SMTP A SÉRIO, contra um servidor de teste local
 * (GreenMail), nunca contra caixas reais.
 *
 * Só corre com PROCESS_EMAIL_TEST_HOST definido — o servidor tem de estar de
 * pé. Receita (nome único, removido no fim):
 *
 *   docker run -d --name lf100372-greenmail -p 127.0.0.1:39993:3993 -p 127.0.0.1:39465:3465 \
 *     -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 \
 *       -Dgreenmail.users=gc.teste:Segredo123@lfimovida.pt,outra.gc:Outra456@lfimovida.pt \
 *       -Dgreenmail.users.login=email' greenmail/standalone:2.1.2
 *   PROCESS_EMAIL_TEST_HOST=127.0.0.1 PROCESS_EMAIL_TEST_IMAP_PORT=39993 PROCESS_EMAIL_TEST_SMTP_PORT=39465 php artisan test --filter=ProcessEmailImapIntegrationTest
 *   docker rm -f lf100372-greenmail
 *
 * Tudo o que não precisa de rede (a lógica do poller, do envio e das rotas) é
 * coberto sempre, com o servidor falso, em ProcessEmailPollerTest e
 * ProcessEmailHttpTest.
 */
class ProcessEmailImapIntegrationTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('PROCESS_EMAIL_TEST_HOST') ?: null;
        if (! $host) {
            $this->markTestSkipped('Sem servidor de email de teste (PROCESS_EMAIL_TEST_HOST).');
        }

        $this->setUpProcessEmail();
        Storage::fake('private');
        config([
            'process_email.imap.host'  => $host,
            'process_email.imap.port'  => (int) (getenv('PROCESS_EMAIL_TEST_IMAP_PORT') ?: 3993),
            'process_email.smtp.host'  => $host,
            'process_email.smtp.port'  => 465,
            'process_email.tls_verify' => false,
        ]);
        // O servidor de teste escuta o SMTPS noutra porta; o 465 da
        // configuração é o que decide o TLS implícito, a porta real vem do env.
        $this->app->instance(SmtpMailerFactory::class, new class extends SmtpMailerFactory {
            public function make(string $email, string $password): \Illuminate\Contracts\Mail\Mailer
            {
                $config = ProcessEmailSender::smtpConfig($email, $password);
                $config['port'] = (int) (getenv('PROCESS_EMAIL_TEST_SMTP_PORT') ?: 3465);
                $config['scheme'] = 'smtps';

                return \Illuminate\Support\Facades\Mail::build($config);
            }
        });
        $this->app->instance(MailboxConnector::class, new ImapConnector());
    }

    public function test_a_wrong_password_is_an_auth_failure(): void
    {
        try {
            (new ImapConnector())->open('gc.teste@lfimovida.pt', 'errada');
            $this->fail('devia ter recusado');
        } catch (MailboxException $e) {
            $this->assertTrue($e->isAuth());
        }

        // Âncora: a certa entra.
        (new ImapConnector())->open('gc.teste@lfimovida.pt', 'Segredo123')->logout();
    }

    public function test_end_to_end_poll_reply_and_the_answer_threads_back(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $number = (string) random_int(700000, 799999);
        [$proposal] = $this->creditProcess($gc, $number);
        $mailbox = UserMailbox::create([
            'user_id' => $gc->id, 'email' => $gc->email, 'password' => 'Segredo123',
            'status' => 'active', 'connected_at' => now(), 'next_poll_at' => now()->subMinute(),
        ]);

        // Entrega na caixa real de teste: um email de processo e um pessoal.
        $imap = (new ImapConnector())->open($gc->email, 'Segredo123');
        $imap->append('INBOX', $this->rawEmail([
            'subject' => "Re: [LF-{$number}] Simulação", 'message_id' => "banco-{$number}@bpi.test",
            'attachments' => [['FINE.pdf', 'application/pdf', $this->pdfBytes()]],
        ]));
        $imap->append('INBOX', $this->rawEmail(['subject' => "Pessoal {$number}"]));
        $imap->logout();

        $result = $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);
        $this->assertTrue($result['ok']);
        $incoming = ProcessEmail::where('proposal_id', $proposal->id)->sole();
        $this->assertSame("Re: [LF-{$number}] Simulação", $incoming->subject);
        $this->assertSame(1, $incoming->attachments()->where('status', 'stored')->count());

        // Responde pela plataforma, pelo SMTP real, para a outra caixa de teste.
        $sent = $this->app->make(ProcessEmailSender::class)->send($gc, $proposal, ['outra.gc@lfimovida.pt'], [], '', 'Resposta de teste', $incoming);

        $other = new ImapClient(config('process_email.imap.host'), (int) config('process_email.imap.port'), false, 10, 30 * 1024 * 1024);
        $other->connect();
        $other->login('outra.gc@lfimovida.pt', 'Outra456');
        $other->examine('INBOX');
        $found = null;
        foreach ($other->fetchHeaders($other->searchUids(0)) as $uid => $entry) {
            if (str_contains($entry['headers'], $sent->message_id)) {
                $found = \App\Services\ProcessEmail\MimeParser::parse($other->fetchRaw($uid));
            }
        }
        $other->logout();

        $this->assertNotNull($found, 'a resposta não chegou ao servidor de teste');
        $this->assertSame("Re: [LF-{$number}] Simulação", $found->subject);
        $this->assertSame("banco-{$number}@bpi.test", $found->inReplyTo);
        $this->assertSame('gc.teste@lfimovida.pt', $found->fromEmail);
        $this->assertSame('Resposta de teste', $found->text);
    }
}
