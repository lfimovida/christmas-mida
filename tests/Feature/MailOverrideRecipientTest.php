<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * LF-100151 — o interruptor MAIL_OVERRIDE_RECIPIENT.
 *
 * É a ÚNICA coisa que impede um ambiente de teste/staging de escrever a
 * clientes reais: o lf.outsmartis.dev corre sobre um dump de PRODUÇÃO, com os
 * emails verdadeiros dos clientes na base de dados. Se este desvio deixar de
 * funcionar em silêncio, o primeiro sinal é um cliente a receber um email de
 * teste.
 *
 * Até 30/08 não tinha um único teste. Fixamos aqui as três formas em que pode
 * falhar:
 *
 *  1. LIGADO — todo o correio vai para o endereço de desvio, e o destinatário
 *     verdadeiro fica preservado no cabeçalho X-Original-To (é o que permite
 *     perceber, na caixa de teste, a quem TERIA sido enviado).
 *  2. DESLIGADO — sem a variável, o correio segue para o destinatário real.
 *     Sem este caso, um teste que só verificasse (1) passaria com um desvio
 *     "sempre ligado", que partiria a produção.
 *  3. STRING VAZIA — tem de se comportar como DESLIGADO. Isto não é
 *     acessório neste repositório: o Coolify passa uma variável de compose
 *     não definida como "" e não como ausente (lição da PR #179). A guarda é
 *     `!empty()`; uma refatoração para `isset()` ou `!== null` armaria o
 *     desvio em produção sem ninguém dar por isso — e um `=== ''` mal posto
 *     desarmá-lo-ia em staging.
 *
 * E, desde a revisão de 30/08, a origem da leitura:
 *
 *  4. O provider tem de ler de config(), não de env(). O `config:cache` do
 *     Laravel salta o LoadEnvironmentVariables, pelo que QUALQUER env() fora
 *     de config/ devolve null com a configuração em cache. Com a leitura em
 *     env(), um único commit de otimização (o Dockerfile já faz
 *     `composer dump-autoload --optimize`) desarmava o desvio em silêncio,
 *     com a variável ainda definida no ambiente.
 */
class MailOverrideRecipientTest extends TestCase
{
    /** Env file that governs the application under test, per test case. */
    private static ?string $envDir = null;
    private static ?string $envFile = null;

    /**
     * Boot the application against a THROWAWAY environment file instead of the
     * repository .env, so what MAIL_OVERRIDE_RECIPIENT is (set / absent /
     * empty) is decided by the test and not by whatever the developer or CI
     * happens to have in .env.
     */
    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        if (self::$envDir !== null) {
            $app->useEnvironmentPath(self::$envDir);
            $app->loadEnvironmentFrom(self::$envFile);
        }

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        $this->forgetOverrideEnv();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (self::$envDir !== null) {
            @unlink(self::$envDir . '/' . self::$envFile);
            @rmdir(self::$envDir);
            self::$envDir = null;
            self::$envFile = null;
        }

        $this->forgetOverrideEnv();
    }

    /**
     * Laravel's env repository is a memoised static and Dotenv is IMMUTABLE:
     * a value left behind by a previous test would win over the .env we are
     * about to write. Clear all three adapters ($_SERVER, $_ENV, putenv) so
     * each case starts from a genuinely blank slate.
     */
    private function forgetOverrideEnv(): void
    {
        foreach (['MAIL_OVERRIDE_RECIPIENT', 'MAIL_OVERRIDE_SUBJECT_PREFIX'] as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    /**
     * Rebuild the application on an env file containing exactly $lines (plus
     * the minimum the framework needs to boot).
     */
    private function bootWithEnv(array $lines): void
    {
        // parent::setUp() já booteou a app uma vez sobre o .env do repositório,
        // que pode ter deixado a variável em $_ENV. Limpar outra vez, senão o
        // Dotenv imutável do ficheiro temporário não lhe toca.
        $this->forgetOverrideEnv();

        self::$envDir = sys_get_temp_dir() . '/lf-mail-override-' . uniqid();
        self::$envFile = '.env.killswitch';
        mkdir(self::$envDir, 0700, true);

        file_put_contents(
            self::$envDir . '/' . self::$envFile,
            implode("\n", array_merge([
                'APP_KEY=base64:AckfSECXIvnK5r28GVIWUAxmbBSjTsmF/0rq2lJxjxw=',
                'APP_DEBUG=false',
                'MAIL_MAILER=array',
            ], $lines)) . "\n"
        );

        $this->refreshApplication();
    }

    /** A trivial mailable — the assertions are all about addressing, not content. */
    private function mailable(): Mailable
    {
        return new class extends Mailable {
            public function build()
            {
                return $this->subject('Aviso de teste')->html('<p>corpo</p>');
            }
        };
    }

    /** The messages the array transport actually accepted. */
    private function sentMessages(): array
    {
        return collect(Mail::mailer('array')->getSymfonyTransport()->messages())->all();
    }

    private function send(): \Symfony\Component\Mime\Email
    {
        Mail::to('cliente.real@exemplo.pt')
            ->cc('copia.real@exemplo.pt')
            ->bcc('oculta.real@exemplo.pt')
            ->send($this->mailable());

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages, 'Esperava exatamente um email enviado.');

        return $messages[0]->getOriginalMessage();
    }

    private static function addresses(array $addresses): array
    {
        return array_map(fn ($a) => $a->getAddress(), $addresses);
    }

    // -- 1. LIGADO ---------------------------------------------------------

    public function test_override_redirects_every_recipient_and_preserves_the_original(): void
    {
        $this->bootWithEnv(['MAIL_OVERRIDE_RECIPIENT=caixa.de.teste@lfimovida.pt']);

        $email = $this->send();

        // O cliente real NÃO recebe.
        $this->assertSame(['caixa.de.teste@lfimovida.pt'], self::addresses($email->getTo()));
        $this->assertSame([], self::addresses($email->getCc()));
        $this->assertSame([], self::addresses($email->getBcc()));

        // ...mas quem TERIA recebido fica registado nos cabeçalhos.
        $headers = $email->getHeaders();
        $this->assertSame('cliente.real@exemplo.pt', $headers->get('X-Original-To')?->getBodyAsString());
        $this->assertSame('copia.real@exemplo.pt', $headers->get('X-Original-Cc')?->getBodyAsString());
        $this->assertSame('oculta.real@exemplo.pt', $headers->get('X-Original-Bcc')?->getBodyAsString());

        // E o assunto vem marcado como teste (prefixo por omissão).
        $this->assertStringStartsWith('[TESTE] ', $email->getSubject());
    }

    public function test_override_subject_prefix_is_configurable_and_not_applied_twice(): void
    {
        $this->bootWithEnv([
            'MAIL_OVERRIDE_RECIPIENT=caixa.de.teste@lfimovida.pt',
            'MAIL_OVERRIDE_SUBJECT_PREFIX="[STAGING] "',
        ]);

        $email = $this->send();

        $this->assertSame('[STAGING] Aviso de teste', $email->getSubject());
        $this->assertSame(1, substr_count($email->getSubject(), '[STAGING]'));
    }

    // -- 2. DESLIGADO ------------------------------------------------------

    public function test_without_the_variable_mail_reaches_the_real_recipient(): void
    {
        // Nenhuma linha MAIL_OVERRIDE_RECIPIENT: é o estado de PRODUÇÃO.
        $this->bootWithEnv([]);

        $email = $this->send();

        $this->assertSame(['cliente.real@exemplo.pt'], self::addresses($email->getTo()));
        $this->assertSame(['copia.real@exemplo.pt'], self::addresses($email->getCc()));
        $this->assertSame(['oculta.real@exemplo.pt'], self::addresses($email->getBcc()));

        // Sem desvio não há cabeçalhos de origem nem prefixo no assunto.
        $this->assertFalse($email->getHeaders()->has('X-Original-To'));
        $this->assertSame('Aviso de teste', $email->getSubject());
    }

    // -- 3. STRING VAZIA (o caso do Coolify) -------------------------------

    public function test_empty_string_behaves_exactly_like_unset(): void
    {
        // O Coolify passa uma variável de compose NÃO definida como "".
        // `!empty("")` é false → o desvio tem de ficar desligado, como se a
        // variável não existisse. Um `isset()` ou `!== null` aqui redirigiria
        // TODO o correio de produção para o endereço vazio.
        $this->bootWithEnv(['MAIL_OVERRIDE_RECIPIENT=']);

        $this->assertSame('', (string) config('mail.override.recipient'));

        $email = $this->send();

        $this->assertSame(['cliente.real@exemplo.pt'], self::addresses($email->getTo()));
        $this->assertSame(['copia.real@exemplo.pt'], self::addresses($email->getCc()));
        $this->assertFalse($email->getHeaders()->has('X-Original-To'));
        $this->assertSame('Aviso de teste', $email->getSubject());
    }

    public function test_whitespace_only_value_fails_closed_and_never_reaches_the_client(): void
    {
        // Um valor só com espaços NÃO é um endereço, mas `!empty(" ")` é true:
        // o desvio ARMA-SE com um destinatário inválido e o envio rebenta em
        // RfcComplianceException. Feio, mas é uma falha FECHADA — o lado certo
        // para um interruptor de segurança: o email nunca sai para o cliente
        // real. Fixamos o comportamento observado para que qualquer mudança
        // (p.ex. um trim() que o transformasse em "desligado", reabrindo o
        // caminho até ao cliente) seja deliberada.
        $this->bootWithEnv(['MAIL_OVERRIDE_RECIPIENT=" "']);

        try {
            Mail::to('cliente.real@exemplo.pt')->send($this->mailable());
            $this->fail('Esperava que o envio falhasse com um destinatário de desvio inválido.');
        } catch (\Symfony\Component\Mime\Exception\RfcComplianceException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $this->sentMessages(), 'Nenhum email pode ter saído.');
    }

    // -- 4. A LEITURA VEM DE config(), NÃO DE env() ------------------------

    /**
     * `php artisan config:cache` salta o LoadEnvironmentVariables, por isso
     * qualquer env() fora de config/ passa a devolver null. Com a leitura em
     * env(), a guarda `!empty()` lia "não configurado" e o desvio desligava-se
     * SOZINHO — num ambiente com dump de produção. A leitura tem de vir de
     * config(), que o config:cache preserva.
     */
    public function test_provider_reads_the_switch_from_config_not_from_env(): void
    {
        $source = file_get_contents(__DIR__ . '/../../app/Providers/AppServiceProvider.php');

        $this->assertStringNotContainsString(
            "env('MAIL_OVERRIDE_RECIPIENT",
            $source,
            'AppServiceProvider tem de ler mail.override.recipient de config(): com config:cache, env() devolve null e o desvio desliga-se em silêncio.'
        );
        $this->assertStringNotContainsString(
            "env('MAIL_OVERRIDE_SUBJECT_PREFIX",
            $source,
            'Idem para o prefixo do assunto.'
        );

        $this->assertStringContainsString("config('mail.override.recipient')", $source);
        $this->assertStringContainsString("config('mail.override.subject_prefix'", $source);
    }

    /** E a entrada de config tem de estar ligada à variável de ambiente. */
    public function test_config_entry_is_wired_to_the_environment_variable(): void
    {
        $this->bootWithEnv(['MAIL_OVERRIDE_RECIPIENT=caixa.de.teste@lfimovida.pt']);

        $this->assertSame('caixa.de.teste@lfimovida.pt', config('mail.override.recipient'));
        $this->assertSame('[TESTE] ', config('mail.override.subject_prefix'));
    }
}
