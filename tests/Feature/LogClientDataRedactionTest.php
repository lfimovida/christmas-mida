<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulateController;
use App\Logging\RedactClientData;
use App\Logging\RedactingLogManager;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100153 — uma QueryException leva o SQL com os bindings na mensagem, e o
 * handler do Laravel regista a mensagem E o objeto (com o `previous`, onde o
 * MariaDB escreve «Duplicate entry '<valor>'»). O RedactClientData, registado
 * em todos os canais pelo RedactingLogManager, tira-os antes de chegarem ao
 * disco.
 *
 * Como no SimulatorLogPrivacyTest (LF-100144), as asserções leem o ficheiro
 * que foi mesmo escrito: o que se testa é o que fica no disco. As exceções são
 * reais, do MariaDB, e não construídas à mão.
 *
 * Mutação verificada: sem o `extend('log', …)` do AppServiceProvider, os testes
 * que leem o ficheiro ficam vermelhos.
 */
class LogClientDataRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const NIF = '512345678';
    private const EMAIL = 'aurelio.peixoto@example.invalid';
    private const PHONE = '912345678';
    private const HOLDER_NAME = 'Aurelio Nascimento Peixoto';
    private const BIRTH_DATE = '1978-04-17';
    private const HEALTH_ANSWER = 'SIM_TEM_DIABETES';

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = storage_path('logs/log-client-data-redaction-test.log');
        @unlink($this->logPath);

        // Um canal acrescentado em runtime, que não está no config/logging.php
        // — o processador tem de o apanhar na mesma — atrás do `stack`, como
        // em produção (LOG_CHANNEL=stack).
        config([
            'logging.default' => 'stack',
            'logging.channels.stack' => [
                'driver' => 'stack',
                'channels' => ['redaction_test'],
                'ignore_exceptions' => false,
            ],
            'logging.channels.redaction_test' => [
                'driver' => 'single',
                'path' => $this->logPath,
                'level' => 'debug',
                'replace_placeholders' => true,
            ],
        ]);
        Log::forgetChannel('stack');
        Log::forgetChannel('redaction_test');
    }

    protected function tearDown(): void
    {
        @unlink($this->logPath);
        parent::tearDown();
    }

    private function logContents(): string
    {
        $this->assertFileExists($this->logPath, 'Nothing was written to the log at all.');

        return (string) file_get_contents($this->logPath);
    }

    private function assertNoClientData(string $log): void
    {
        $this->assertStringNotContainsString(self::NIF, $log, 'The NIF was written to the log.');
        $this->assertStringNotContainsString(self::EMAIL, $log, 'The email was written to the log.');
        $this->assertStringNotContainsString(self::PHONE, $log, 'The phone was written to the log.');
        $this->assertStringNotContainsString(self::HOLDER_NAME, $log, 'The client name was written to the log.');
        $this->assertStringNotContainsString('Nascimento', $log, 'Part of the client name was written to the log.');
        $this->assertStringNotContainsString(self::BIRTH_DATE, $log, 'The date of birth was written to the log.');
        $this->assertStringNotContainsString(self::HEALTH_ANSWER, $log, 'A health answer was written to the log.');
    }

    /** A real duplicate-key violation on `users.email`, with the client in the bindings. */
    private function duplicateUserException(): QueryException
    {
        User::factory()->create(['email' => self::EMAIL]);

        try {
            User::factory()->create([
                'email' => self::EMAIL,
                'name' => self::HOLDER_NAME,
                'phone_number' => self::PHONE,
            ]);
        } catch (QueryException $e) {
            // Premissa do teste: a mensagem crua tem mesmo os dados.
            $this->assertStringContainsString(self::EMAIL, $e->getMessage());
            $this->assertStringContainsString(self::HOLDER_NAME, $e->getMessage());

            return $e;
        }

        $this->fail('The duplicate insert did not throw a QueryException.');
    }

    public function test_the_log_manager_is_the_redacting_one(): void
    {
        $this->assertInstanceOf(RedactingLogManager::class, $this->app->make('log'));
    }

    /** O caminho do handler do Laravel: mensagem + `context.exception` (com `previous`). */
    public function test_a_reported_query_exception_keeps_the_diagnostics_but_not_the_client(): void
    {
        $e = $this->duplicateUserException();

        report($e);

        $log = $this->logContents();
        $this->assertNoClientData($log);

        // O diagnóstico fica: a classe, o SQLSTATE, o código do driver e o SQL
        // com os marcadores.
        // (o Laravel 11 lança a subclasse UniqueConstraintViolationException)
        $this->assertStringContainsString('UniqueConstraintViolationException', $log);
        $this->assertStringContainsString('SQLSTATE[23000]', $log);
        $this->assertStringContainsString('"sqlstate":"23000"', $log);
        $this->assertStringContainsString('"driver_code":1062', $log);
        $this->assertStringContainsString('Duplicate entry', $log);
        $this->assertStringContainsString('users_email_unique', $log, 'The violated key is the diagnostic.');
        $this->assertMatchesRegularExpression('/insert into `users` \(`name`, `email`.*values \(\?, \?/', $log);
        $this->assertStringContainsString('LogClientDataRedactionTest.php', $log, 'The file/trace must survive.');
    }

    /** O padrão `"Erro: " . $e->getMessage()`: só texto, já com os valores interpolados. */
    public function test_a_query_exception_message_concatenated_into_the_log_message_is_redacted(): void
    {
        $e = $this->duplicateUserException();

        Log::error('Error creating user: '.$e->getMessage());

        $log = $this->logContents();
        $this->assertNoClientData($log);
        $this->assertStringContainsString('Error creating user: SQLSTATE[23000]', $log);
        $this->assertStringContainsString('insert into `users` (`name`, `email`, `email_verified_at`, `password`, `remember_token`, `phone_number`, `updated_at`, `created_at`) values (?, ?, ?, ?, ?, ?, ?, ?))', $log);
    }

    /**
     * O caso do cartão: SimulateController::saveSimulation() apanha a falha ao
     * gravar e regista-a. Uma falha real do MariaDB (simulation_type maior que
     * a coluna) com o form_data do simulador nos bindings.
     */
    public function test_a_failed_simulation_save_does_not_write_the_form_to_the_log(): void
    {
        $formData = [
            'policyHolderNIF' => self::NIF,
            'policyHolderName' => self::HOLDER_NAME,
            'birthDay1Insurance' => self::BIRTH_DATE,
            'quoteQuestions' => [['questionId' => 1, 'answer' => self::HEALTH_ANSWER]],
            'capital' => 150000,
        ];

        $save = new \ReflectionMethod(SimulateController::class, 'saveSimulation');
        $result = $save->invoke(
            app(SimulateController::class),
            str_repeat('v', 300),   // não cabe no varchar(255): Data too long
            $formData,
            ['premiumTotal' => 12.34],
            true,
            self::EMAIL,
            self::PHONE,
        );

        $this->assertNull($result, 'The save was supposed to fail and be swallowed.');

        $log = $this->logContents();
        $this->assertNoClientData($log);
        $this->assertStringContainsString('Error saving simulation', $log);
        $this->assertStringContainsString('QueryException', $log);
        $this->assertStringContainsString('"sqlstate":"22001"', $log);
        $this->assertMatchesRegularExpression('/insert into `simulations` \(.*`form_data`.*\) values \(\?, \?/', $log);
    }

    public function test_client_keys_in_the_context_are_redacted_and_the_rest_kept(): void
    {
        Log::info('Simulation context', [
            'policyHolderNIF' => self::NIF,
            'holder_name' => self::HOLDER_NAME,
            'birth_date' => self::BIRTH_DATE,
            'quote_questions' => [['answer' => self::HEALTH_ANSWER]],
            'note' => 'cliente '.self::EMAIL.' ligou de '.self::PHONE,
            'capital' => 150000,
            'simulation_type' => 'vp',
        ]);

        $log = $this->logContents();
        $this->assertNoClientData($log);
        $this->assertStringContainsString('"capital":150000', $log);
        $this->assertStringContainsString('"simulation_type":"vp"', $log);
        $this->assertStringContainsString('[redacted:email]', $log);
    }

    /** Uma exceção sem nada a tirar segue como objeto (formato normal do formatter). */
    public function test_an_exception_without_client_data_is_logged_untouched(): void
    {
        $e = new \RuntimeException('Real Vida token expired');

        $record = (new RedactClientData())(new \Monolog\LogRecord(
            new \DateTimeImmutable(), 'test', \Monolog\Level::Error, 'x', ['exception' => $e]
        ));

        $this->assertSame($e, $record->context['exception']);
    }

    /** O SQL interpolado de um update: ficam as colunas, saem os valores. */
    public function test_interpolated_update_sql_keeps_columns_and_drops_values(): void
    {
        $redacted = (new RedactClientData())->redactString(
            'Falhou: SQLSTATE[HY000]: General error (Connection: mysql, SQL: update `policyholders` set `name` = '
            .self::HOLDER_NAME.', `nif` = '.self::NIF.', `birth_date` = '.self::BIRTH_DATE
            .' where `id` = 42 and `deleted_at` is null)'
        );

        $this->assertSame(
            'Falhou: SQLSTATE[HY000]: General error (Connection: mysql, SQL: update `policyholders` set `name` = ?, `nif` = ?, `birth_date` = ? where `id` = ? and `deleted_at` is null)',
            $redacted
        );
    }

    public function test_the_sentry_driver_still_resolves(): void
    {
        config(['logging.channels.sentry_probe' => ['driver' => 'sentry', 'level' => 'error']]);

        $this->assertNotNull(Log::channel('sentry_probe'));
    }
}
