<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulateController;
use App\Logging\RedactClientData;
use App\Logging\RedactedException;
use App\Logging\RedactingLogManager;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

/**
 * LF-100153 — a QueryException carries the SQL with the bindings in its
 * message, and Laravel's handler logs the message AND the object (with
 * `previous`, where MariaDB writes «Duplicate entry '<value>'»).
 * RedactClientData, registered on every channel by RedactingLogManager, strips
 * them before they reach the disk.
 *
 * As in SimulatorLogPrivacyTest (LF-100144), the assertions read the file that
 * was actually written: what is tested is what lands on disk. The exceptions
 * are real MariaDB ones, not built by hand.
 *
 * Mutation checked: without the `extend('log', …)` in AppServiceProvider, the
 * tests that read the file go red.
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

        // A channel added at runtime, not in config/logging.php — the processor
        // must catch it anyway — behind the `stack`, as in production
        // (LOG_CHANNEL=stack).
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
            // Test premise: the raw message really carries the data.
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

    /** Laravel's handler path: message + `context.exception` (with `previous`). */
    public function test_a_reported_query_exception_keeps_the_diagnostics_but_not_the_client(): void
    {
        $e = $this->duplicateUserException();

        report($e);

        $log = $this->logContents();
        $this->assertNoClientData($log);

        // The diagnostics stay: the original class, the SQLSTATE, the driver
        // code, the SQL with placeholders and the stack trace, in the usual
        // `[object] (…)` + `[stacktrace]` + `[previous exception]` layout.
        // (Laravel 11 throws the UniqueConstraintViolationException subclass;
        // the context is JSON, so class names come out with `\\`)
        $plain = str_replace('\\\\', '\\', $log);
        $this->assertStringContainsString('[object] (App\\Logging\\RedactedException(code: 23000): [Illuminate\\Database\\UniqueConstraintViolationException] SQLSTATE[23000]', $plain);
        $this->assertStringContainsString('[previous exception] [object] (App\\Logging\\RedactedException(code: 23000): [PDOException]', $plain);
        $this->assertStringContainsString('1062 Duplicate entry', $log);
        $this->assertStringContainsString('users_email_unique', $log, 'The violated key is the diagnostic.');
        $this->assertMatchesRegularExpression('/insert into `users` \(`name`, `email`.*values \(\?, \?/', $log);
        $this->assertStringContainsString('[stacktrace]', $log);
        $this->assertStringContainsString('LogClientDataRedactionTest.php', $log, 'The file/trace must survive.');
    }

    /** The `"Error: " . $e->getMessage()` pattern: text only, values already interpolated. */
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
     * The card's case: SimulateController::saveSimulation() catches the save
     * failure and logs it. A real MariaDB failure (simulation_type longer than
     * the column) with the simulator's form_data in the bindings.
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
            str_repeat('v', 300),   // doesn't fit varchar(255): Data too long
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
        $this->assertStringContainsString('RedactedException(code: 22001): [Illuminate\\Database\\QueryException]', str_replace('\\\\', '\\', $log));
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

    /**
     * Objects the formatter would serialise on its own: a stdClass from
     * json_decode() (e.g. an insurer's response) through its public
     * properties, and a Stringable through __toString().
     */
    public function test_plain_objects_and_stringables_in_the_context_are_redacted(): void
    {
        $response = json_decode(json_encode([
            'nif' => self::NIF,
            'holder' => ['email' => self::EMAIL, 'name' => 'cliente '.self::PHONE],
            'status' => 'rejected',
        ]));
        $stringable = new class(self::EMAIL, self::NIF) implements \Stringable
        {
            public function __construct(private string $email, private string $nif) {}

            public function __toString(): string
            {
                return "contacto {$this->email} nif {$this->nif}";
            }
        };

        Log::info('Insurer response', ['response' => $response, 'summary' => $stringable]);

        $log = $this->logContents();
        $this->assertNoClientData($log);
        $this->assertStringContainsString('"status":"rejected"', $log, 'Non-client data in the object must stay.');
        $this->assertStringContainsString('"nif":"[redacted]"', $log);
        $this->assertStringContainsString('contacto [redacted:email] nif [redacted:9digits]', $log);
    }

    /** An exception with nothing to strip goes through as the same object. */
    public function test_an_exception_without_client_data_is_logged_untouched(): void
    {
        $e = new \RuntimeException('Real Vida token expired');

        $record = (new RedactClientData())(new \Monolog\LogRecord(
            new \DateTimeImmutable(), 'test', \Monolog\Level::Error, 'x', ['exception' => $e]
        ));

        $this->assertSame($e, $record->context['exception']);
    }

    /** The interpolated SQL of an update: the columns stay, the values go. */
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

    /**
     * The `sentry` log channel (LOG_STACK=single,sentry in production) only
     * sends an exception event — stack trace, grouping — when it gets a
     * Throwable in `context.exception`. The redacted stand-in must keep that,
     * without the client data, and with the original frames.
     */
    public function test_the_sentry_channel_still_receives_a_db_error_as_a_clean_exception(): void
    {
        $transport = new class implements TransportInterface
        {
            /** @var Event[] */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        $hub = new Hub(ClientBuilder::create(['dsn' => 'http://public@sentry.invalid/1'])
            ->setTransport($transport)
            ->getClient());
        $this->app->instance(HubInterface::class, $hub);

        config([
            'logging.channels.stack.channels' => ['redaction_test', 'sentry_probe'],
            'logging.channels.sentry_probe' => ['driver' => 'sentry', 'level' => 'error'],
        ]);
        Log::forgetChannel('stack');

        $e = $this->duplicateUserException();
        Log::error('Error creating user', ['exception' => $e]);

        $this->assertCount(1, $transport->events, 'The sentry channel sent nothing.');
        $exceptions = $transport->events[0]->getExceptions();
        $this->assertNotEmpty($exceptions, 'The sentry channel sent a bare message instead of an exception.');

        $values = implode("\n", array_map(fn ($x) => $x->getType().': '.$x->getValue(), $exceptions));
        foreach ([self::EMAIL, self::HOLDER_NAME, self::PHONE] as $leak) {
            $this->assertStringNotContainsString($leak, $values, 'Client data reached the sentry channel.');
        }
        $this->assertStringContainsString(RedactedException::class, $values);
        $this->assertStringContainsString('[Illuminate\\Database\\UniqueConstraintViolationException] SQLSTATE[23000]', $values);

        $files = [];
        foreach ($exceptions as $exception) {
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $files[] = $frame->getFile();
            }
        }
        $this->assertNotEmpty(
            preg_grep('/LogClientDataRedactionTest\.php$/', $files),
            'The stack trace sent to Sentry lost the original frames.'
        );
    }

    public function test_the_sentry_driver_still_resolves(): void
    {
        config(['logging.channels.sentry_probe' => ['driver' => 'sentry', 'level' => 'error']]);

        $this->assertNotNull(Log::channel('sentry_probe'));
    }
}
