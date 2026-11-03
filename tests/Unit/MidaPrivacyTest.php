<?php

namespace Tests\Unit;

use App\Services\Mida\MidaErrorReporter;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MidaPrivacyTest extends TestCase
{
    public function test_unknown_tool_name_is_not_reflected_in_error_serialization(): void
    {
        $marker = 'CUSTOMER_SECRET_MARKER_F01_847291';
        $result = app(\App\Services\Mida\MidaToolRegistry::class)->execute($marker, [], new \App\Models\User);
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString($marker, json_encode($result));
    }

    public function test_tool_controller_errors_do_not_serialize_private_messages(): void
    {
        $marker = 'CUSTOMER_SECRET_MARKER_F01_847291';
        $method = new \ReflectionMethod(\App\Services\Mida\MidaToolRegistry::class, 'invokeController');
        $user = new \App\Models\User;
        foreach ([\Illuminate\Validation\ValidationException::withMessages(['customer' => $marker]), new \Symfony\Component\HttpKernel\Exception\HttpException(403, $marker)] as $exception) {
            $result = $method->invoke(app(\App\Services\Mida\MidaToolRegistry::class), fn () => throw $exception, $user);
            $this->assertFalse($result['ok']);
            $this->assertStringNotContainsString($marker, json_encode($result));
        }
    }

    public function test_sdk_scope_cannot_attach_private_request_or_breadcrumbs_to_safe_error(): void
    {
        $marker = 'CUSTOMER_SECRET_MARKER_F01_847291';
        $event = \Sentry\Event::createEvent();
        $event->setMessage('Mida operation failed.');
        $event->setRequest(['data' => $marker, 'headers' => ['Authorization' => $marker]]);
        $event->setExtra(['sql_bindings' => [$marker]]);
        $event->setContext('private', ['prompt' => $marker]);
        $event->setBreadcrumb([new \Sentry\Breadcrumb('error', 'default', 'sql', $marker)]);
        $safe = MidaErrorReporter::boundedEvent($event);
        $this->assertSame([], $safe->getRequest());
        $this->assertSame([], $safe->getExtra());
        $this->assertSame([], $safe->getBreadcrumbs());
        $this->assertSame([], $safe->getExceptions());
        $this->assertNull($safe->getUser());
        $this->assertArrayNotHasKey('private', $safe->getContexts());
        $this->assertSame('Mida operation failed.', $safe->getMessage());
    }

    public function test_non_mida_event_is_returned_unchanged_for_laravel_sentry(): void
    {
        $event = \Sentry\Event::createEvent();
        $event->setMessage('Application exception with technical context');
        $event->setRequest(['url' => 'https://internal.example/api']);
        $event->setExtra(['safe_code' => 'E_RUNTIME']);

        $this->assertSame($event, MidaErrorReporter::boundedEvent($event));
        $this->assertSame(['safe_code' => 'E_RUNTIME'], $event->getExtra());
        $this->assertSame(['url' => 'https://internal.example/api'], $event->getRequest());
    }

    /** LF-1560 (R2-2): the portal session's per-tab secret and the service signature never reach Sentry/GlitchTip. */
    public function test_portal_session_secret_headers_are_scrubbed_from_every_event(): void
    {
        $tab = str_repeat('ab', 32);
        $event = \Sentry\Event::createEvent();
        $event->setMessage('Application exception on the docs page');
        $event->setRequest(['url' => 'https://lf.test/docs/x/portais/sessoes/y', 'headers' => [
            'X-Portal-Tab'             => $tab,
            'x-portal-robot-signature' => 't=1,v1=deadbeef',
            'Accept'                   => 'application/json',
        ]]);

        $safe = MidaErrorReporter::boundedEvent($event);

        $headers = $safe->getRequest()['headers'];
        $this->assertSame('[Filtered]', $headers['X-Portal-Tab']);
        $this->assertSame('[Filtered]', $headers['x-portal-robot-signature']);
        $this->assertSame('application/json', $headers['Accept']);
        $this->assertStringNotContainsString($tab, json_encode($safe->getRequest()));
    }

    public function test_mida_event_keeps_safe_exception_metadata_without_private_payload(): void
    {
        $event = \Sentry\Event::createEvent();
        $event->setMessage('Mida operation failed');
        $event->setTags([
            'mida.exception' => \RuntimeException::class,
            'mida.stage' => 'persist',
            'mida.user_id' => '847291',
        ]);
        $event->setExtra(['prompt' => 'CUSTOMER_SECRET_MARKER_F01_847291']);

        $safe = MidaErrorReporter::boundedEvent($event);

        $this->assertSame(\RuntimeException::class, $safe->getTags()['mida.exception']);
        $this->assertSame('persist', $safe->getTags()['mida.stage']);
        $this->assertArrayNotHasKey('mida.user_id', $safe->getTags());
        $this->assertSame([], $safe->getExtra());
    }

    public function test_reporter_does_not_log_exception_or_untrusted_identifiers(): void
    {
        Log::spy();
        $marker = 'CUSTOMER_SECRET_MARKER_F01_847291';

        (new MidaErrorReporter)->captureToolFailure(
            new RuntimeException($marker),
            $marker,
            [$marker => $marker],
            null,
            null,
        );

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($marker): bool {
            return ! str_contains($message, $marker)
                && ! str_contains(json_encode($context), $marker)
                && ($context['error_class'] ?? null) === RuntimeException::class;
        });
    }

    public function test_safe_event_keeps_exception_stack_and_technical_context(): void
    {
        $marker = 'PRIVATE_PROMPT_MARKER';
        $frame = new \Sentry\Frame('chat', 'MidaChatService.php', 42, null, null, ['prompt' => $marker]);
        $frame->setContextLine($marker);
        $event = \Sentry\Event::createEvent();
        $event->setTag('mida.kind', 'tool');
        $event->setTag('mida.tool', 'navigate_platform');
        $event->setContext('mida', ['user_id' => 123, 'conversation_id' => 456, 'prompt' => $marker]);
        $event->setExceptions([new \Sentry\ExceptionDataBag(new RuntimeException($marker), new \Sentry\Stacktrace([$frame]))]);
        $safe = MidaErrorReporter::boundedEvent($event);
        $this->assertSame(RuntimeException::class, $safe->getExceptions()[0]->getType());
        $this->assertSame('Mida operation failed.', $safe->getExceptions()[0]->getValue());
        $this->assertSame([], $safe->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars());
        $this->assertNull($safe->getExceptions()[0]->getStacktrace()->getFrames()[0]->getContextLine());
        $this->assertSame(42, $safe->getExceptions()[0]->getStacktrace()->getFrames()[0]->getLine());
        $this->assertSame('navigate_platform', $safe->getTags()['mida.tool']);
        $this->assertSame(['user_id' => 123, 'conversation_id' => 456], $safe->getContexts()['mida']);
    }

    public function test_mida_capture_occurs_inside_its_scope_without_leaking_tags(): void
    {
        Log::spy();
        $previous = \Sentry\SentrySdk::getCurrentHub();
        $client = \Mockery::mock(\Sentry\ClientInterface::class);
        $client->shouldReceive('getOptions')->andReturn(new \Sentry\Options([]));
        $client->shouldReceive('getIntegration')->andReturn(null);
        $captured = null;
        $captureError = null;
        $client->shouldReceive('captureException')->once()->andReturnUsing(function ($exception, $scope) use (&$captured, &$captureError) {
            try {
                $event = \Sentry\Event::createEvent();
                $event->setExceptions([new \Sentry\ExceptionDataBag($exception)]);
                $captured = $scope->applyToEvent($event);
            } catch (\Throwable $error) {
                $captureError = $error;
            }

            return null;
        });
        \Sentry\SentrySdk::setCurrentHub(new \Sentry\State\Hub($client));
        try {
            $this->assertTrue(function_exists('\\Sentry\\captureException'));
            $this->assertTrue(function_exists('\\Sentry\\configureScope'));
            $this->assertSame($client, \Sentry\SentrySdk::getCurrentHub()->getClient());
            \Sentry\configureScope(fn ($scope) => $scope->setTag('module', 'other'));
            (new MidaErrorReporter)->captureToolFailure(new RuntimeException('PRIVATE_VALUE'), 'navigate_platform', [], null, 456);
            $this->assertNull($captureError, $captureError?->getMessage() ?? '');
            $this->assertNotNull($captured);
            $this->assertSame('tool', $captured->getTags()['mida.kind']);
            $this->assertSame('navigate_platform', $captured->getTags()['mida.tool']);
            $after = null;
            \Sentry\configureScope(function ($scope) use (&$after): void {
                $after = $scope->applyToEvent(\Sentry\Event::createEvent());
            });
            $this->assertSame(['module' => 'other'], $after->getTags());
        } finally {
            \Sentry\SentrySdk::setCurrentHub($previous);
        }
    }

    public function test_operational_error_messages_distinguish_safe_failure_types(): void
    {
        $type = \App\Services\Mida\MidaProviderException::class;
        $deadline = 'O pedido demorou demasiado tempo. Tente uma pergunta mais simples.';
        $this->assertSame($deadline, $type::publicFailure(new RuntimeException($deadline)));
        $this->assertStringContainsString('indisponível', $type::publicFailure(new $type('PRIVATE', 503)));
        $this->assertStringContainsString('sobrecarregado', $type::publicFailure(new $type('PRIVATE', 429)));
        $this->assertStringNotContainsString('PRIVATE', $type::publicFailure(new RuntimeException('PRIVATE')));
        $this->assertStringContainsString('atualizar', $type::publicFailure(new RuntimeException('Mida lifecycle lock unavailable.')));
    }
}
