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
                && ! str_contains(implode('|', array_map('strval', $context)), $marker)
                && ($context['error_class'] ?? null) === RuntimeException::class;
        });
    }
}
