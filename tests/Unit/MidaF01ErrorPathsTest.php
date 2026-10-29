<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PDOException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Regression coverage for reproduced LF-100444/F01 exposure paths.
 * Uses synthetic data and HTTP fakes; no real telemetry or provider calls.
 */
final class MidaF01ErrorPathsTest extends TestCase
{
    private const MARKER = 'CUSTOMER_SECRET_MARKER_F01_847291';

    /** @var array{root: object, handler: TestHandler}|null */
    private ?array $logCapture = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.debug', false);
        config()->set('services.mida.azure.endpoint', 'https://synthetic.invalid');
        config()->set('services.mida.azure.deployment', 'synthetic');
        config()->set('services.mida.azure.api_version', '2024-10-21');
        config()->set('services.mida.azure.api_key', 'synthetic-key');
        config()->set('sentry.dsn', null);
        Http::preventStrayRequests();

        $handler = new TestHandler;
        $monolog = new MonologLogger('lf100444-baseline', [$handler]);
        $root = Log::getFacadeRoot();
        Log::swap(new Logger($monolog));
        $this->logCapture = ['root' => $root, 'handler' => $handler];
    }

    protected function tearDown(): void
    {
        if ($this->logCapture !== null) {
            Log::swap($this->logCapture['root']);
            $this->logCapture = null;
        }

        parent::tearDown();
    }

    public function test_privacy_reporter_logs_raw_tool_exception_message(): void
    {
        (new MidaErrorReporter)->captureToolFailure(
            new RuntimeException('private tool result: '.self::MARKER),
            'synthetic_tool',
            ['customer_note' => self::MARKER],
            null,
            847291,
        );

        $this->assertLogsExcludeMarker();
    }

    public function test_privacy_reporter_logs_query_exception_message_and_bindings(): void
    {
        $exception = new \Illuminate\Database\QueryException(
            'mysql',
            'select * from customers where note = ?',
            [self::MARKER],
            new PDOException('SQLSTATE[HY000]: private value '.self::MARKER),
        );

        (new MidaErrorReporter)->captureTurnFailure($exception, null, 847291, 'persist');

        $this->assertLogsExcludeMarker();
    }

    public function test_privacy_provider_logs_external_error_body(): void
    {
        Http::fake(function (Request $request) {
            return Http::response(['error' => ['message' => self::MARKER]], 500);
        });

        try {
            (new AzureOpenAIProvider(sleeper: static function (float $seconds): void {}))
                ->chat([['role' => 'user', 'content' => 'synthetic']]);
        } catch (Throwable $exception) {
            $this->assertInstanceOf(MidaProviderException::class, $exception);
            $this->assertSame(500, $exception->status);
        }

        $this->assertLogsExcludeMarker();
    }

    public function test_privacy_provider_chains_connection_exception_with_private_transport_message(): void
    {
        Http::fake(function () {
            throw new ConnectionException('POST https://synthetic.invalid: private prompt '.self::MARKER);
        });

        try {
            (new AzureOpenAIProvider(sleeper: static function (float $seconds): void {}))
                ->chat([['role' => 'user', 'content' => self::MARKER]]);
            $this->fail('Expected provider failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(AzureOpenAIProvider::UNREACHABLE_MESSAGE, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString(self::MARKER, (string) $exception->getPrevious()?->getMessage());
        }

        $this->assertLogsExcludeMarker();
    }

    private function assertLogsExcludeMarker(): void
    {
        self::assertNotNull($this->logCapture);
        $records = $this->logCapture['handler']->getRecords();
        $serialised = json_encode($records, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::MARKER, $serialised);
    }

    public function test_non_mida_failure_retains_the_default_laravel_reporter(): void
    {
        $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $exception = new RuntimeException('Synthetic failure in another module');
        $handler->report($exception);
        $record = $this->logCapture['handler']->getRecords()[0];
        $this->assertSame($exception->getMessage(), $record['message']);
        $this->assertSame($exception, $record['context']['exception']);
    }

    public function test_privacy_global_handler_render_does_not_expose_private_exception(): void
    {
        $request = HttpRequest::create('/web-api/mida/synthetic', 'GET', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $exception = new RuntimeException('render private value '.self::MARKER);
        $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $exception);

        $this->assertStringNotContainsString(self::MARKER, (string) $response->getContent());
        $this->assertLogsExcludeMarker();
    }

    public function test_unhandled_mida_failure_uses_the_private_reporter_only(): void
    {
        app()->instance('request', HttpRequest::create('/web-api/mida/conversations/1/messages', 'POST'));
        app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report(new RuntimeException('private prompt '.self::MARKER));
        $this->assertLogsExcludeMarker();
        $records = $this->logCapture['handler']->getRecords();
        $this->assertSame('Mida turn failed', $records[0]['message']);
        $this->assertSame(RuntimeException::class, $records[0]['context']['error_class']);
        $this->assertSame('unhandled', $records[0]['context']['mida.stage']);
    }

    public function test_privacy_runtime_and_validation_failures_do_not_log_private_content(): void
    {
        $reporter = new MidaErrorReporter;
        $reporter->captureTurnFailure(new RuntimeException('runtime '.self::MARKER), null, 847291, 'runtime');
        $reporter->captureTurnFailure(
            ValidationException::withMessages(['customer' => self::MARKER]),
            null,
            847291,
            'validation',
        );

        $this->assertLogsExcludeMarker();
    }

    public function test_privacy_exception_trace_arguments_do_not_expose_private_content(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        Http::fake(fn () => Http::response(['error' => ['message' => self::MARKER]], 500));

        try {
            (new AzureOpenAIProvider(sleeper: static function (float $seconds): void {}))
                ->chat([['role' => 'user', 'content' => self::MARKER]]);
            $this->fail('Expected provider failure.');
        } catch (MidaProviderException $exception) {
            $trace = $this->stringTraceArguments($exception->getTrace());
            $this->assertStringNotContainsString(self::MARKER, $trace);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', (string) $previous);
            }
        }
    }

    private function stringTraceArguments(array $trace): string
    {
        $values = [];
        foreach ($trace as $frame) {
            foreach (($frame['args'] ?? []) as $argument) {
                if (is_string($argument) || is_int($argument) || is_float($argument) || is_bool($argument)) {
                    $values[] = (string) $argument;
                } elseif (is_array($argument)) {
                    $values[] = $this->stringTraceValues($argument);
                }
            }
        }

        return implode('|', $values);
    }

    private function stringTraceValues(array $values): string
    {
        $result = [];
        foreach ($values as $value) {
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                $result[] = (string) $value;
            } elseif (is_array($value)) {
                $result[] = $this->stringTraceValues($value);
            }
        }

        return implode('|', $result);
    }
}
