<?php

namespace App\Services\Mida;

use App\Logging\RedactClientData;
use App\Models\User;
use App\Support\PublicTokenScrubber;
use Illuminate\Support\Facades\Log;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Throwable;

/**
 * Sends Mida's failures to Sentry/GlitchTip with enough context to debug them
 * and nothing that would leak a client's data.
 *
 * Why this exists: before it, a tool that threw produced a generic PT-PT apology
 * to the user and a line in laravel.log that nobody reads. The agent talks to
 * production data on behalf of 20 different roles — a tool that started failing
 * for one role only is invisible without this.
 *
 * The sanitisation rule is absolute and enforced here, not in the callers:
 * tool ARGUMENTS carry client names, NIFs, phone numbers, capitais and
 * cancellation reasons. We report argument KEYS (so we know the shape of the
 * call that broke) and NEVER their values. Same for the provider: the status
 * code and a short, non-body error string, never the message array.
 *
 * Every method is best-effort. A GlitchTip outage, a missing DSN or an SDK that
 * is not even installed must never turn a degraded reply into a 500 — hence the
 * function_exists guards and the swallowing try/catch around every capture.
 */
class MidaErrorReporter
{
    /**
     * Request headers never sent to Sentry/GlitchTip, for ANY event (not only
     * Mida's). LF-1560 (review of #805, R2-2): X-Portal-Tab is the per-tab
     * secret of a streamed portal session; the signature header is a live HMAC.
     */
    public const SCRUBBED_HEADERS = ['x-portal-tab', 'x-portal-robot-signature'];

    /**
     * LF-100645 (auditoria #33) — a exceção não tratada chega ao SDK do
     * Sentry/GlitchTip pela integração do handler, fora do Monolog, e por isso
     * ao lado da RedactClientData (LF-100153): o `getMessage()` de uma
     * QueryException traz o SQL com os bindings (NIF, email). Aqui o texto de
     * cada exceção e a mensagem do evento passam pelo mesmo redactor.
     */
    private static function redactClientData(\Sentry\Event $event): void
    {
        $redactor = new RedactClientData();
        $clean = static fn (string $text): string => PublicTokenScrubber::scrub($redactor->redactString($text));
        $cleanArray = static fn (array $values): array => $redactor->redactContext(PublicTokenScrubber::scrubArray($values));

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($clean($exception->getValue()));
        }
        $message = $event->getMessage();
        if ($message !== null && $message !== '') {
            $formatted = $event->getMessageFormatted();
            $event->setMessage($clean($message), $event->getMessageParams(), $formatted === null ? null : $clean($formatted));
        }

        // Pedido: URL, query string, Referer/Origin e o resto com o código do link.
        if ($event->getRequest() !== []) {
            $event->setRequest($cleanArray($event->getRequest()));
        }
        if ($event->getTransaction() !== null) {
            $event->setTransaction(PublicTokenScrubber::scrub($event->getTransaction()));
        }
        $event->setTags(PublicTokenScrubber::scrubArray($event->getTags()));

        // Spans das transações (pedidos http.client, SQL, vistas): descrição e URLs.
        foreach ($event->getSpans() as $span) {
            if ($span->getDescription() !== null) {
                $span->setDescription($clean($span->getDescription()));
            }
            $span->setData($cleanArray($span->getData()));
            $span->setTags(PublicTokenScrubber::scrubArray($span->getTags()));
        }

        // Breadcrumbs, extra e contexts também não passam pelo Monolog.
        $crumbs = [];
        foreach ($event->getBreadcrumbs() as $crumb) {
            if ($crumb->getMessage() !== null) {
                $crumb = $crumb->withMessage($clean($crumb->getMessage()));
            }
            foreach ($cleanArray($crumb->getMetadata()) as $name => $value) {
                $crumb = $crumb->withMetadata((string) $name, $value);
            }
            $crumbs[] = $crumb;
        }
        $event->setBreadcrumb($crumbs);
        $event->setExtra($cleanArray($event->getExtra()));
        foreach ($event->getContexts() as $name => $data) {
            $event->setContext((string) $name, $cleanArray($data));
        }
    }

    /**
     * LF-100645 — before_send_transaction: as transações (SENTRY_TRACES_SAMPLE_RATE)
     * não passam pelo before_send e levam o mesmo pedido, Referer e spans. Só
     * limpa; não reconstrói o evento como a via Mida de boundedEvent.
     */
    public static function boundedTransaction(#[\SensitiveParameter] \Sentry\Event $event): \Sentry\Event
    {
        self::redactClientData($event);

        return $event;
    }

    public static function boundedEvent(#[\SensitiveParameter] \Sentry\Event $event): \Sentry\Event
    {
        $request = $event->getRequest();
        if (isset($request['headers']) && is_array($request['headers'])) {
            foreach (array_keys($request['headers']) as $name) {
                if (in_array(strtolower((string) $name), self::SCRUBBED_HEADERS, true)) {
                    $request['headers'][$name] = '[Filtered]';
                }
            }
            $event->setRequest($request);
        }

        self::redactClientData($event);

        $message = $event->getMessage() ?? '';
        $isMida = str_starts_with($message, 'Mida') || str_starts_with($message, 'Azure OpenAI')
            || isset($event->getTags()['mida.kind']);
        if (! $isMida) {
            return $event;
        }

        // Build a fresh event after all SDK processors: no inherited request,
        // exception, SQL breadcrumbs, credentials or arbitrary scope context.
        $safe = \Sentry\Event::createEvent($event->getId());
        $safe->setMessage('Mida operation failed.');
        $safe->setLevel($event->getLevel());
        $safe->setEnvironment($event->getEnvironment());
        $safe->setRelease($event->getRelease());
        $exceptions = [];
        foreach ($event->getExceptions() as $exception) {
            $frames = [];
            if ($exception->getStacktrace()) {
                foreach ($exception->getStacktrace()->getFrames() as $frame) {
                    $frames[] = new Frame($frame->getFunctionName(), $frame->getFile(), $frame->getLine(), null, $frame->getAbsoluteFilePath(), [], $frame->isInApp());
                }
            }
            $exceptions[] = new ExceptionDataBag(
                new \RuntimeException('Mida operation failed.'),
                $frames === [] ? null : new Stacktrace($frames),
            );
            $exceptions[array_key_last($exceptions)]->setType($exception->getType());
        }
        if ($exceptions !== []) {
            $safe->setExceptions($exceptions);
        }
        foreach (['mida.kind', 'mida.tool', 'mida.provider', 'mida.stage', 'mida.exception', 'mida.azure_status', 'mida.azure_code', 'mida.streaming'] as $key) {
            $value = $event->getTags()[$key] ?? null;
            if (! is_string($value)) {
                continue;
            }
            $valid = match ($key) {
                'mida.kind' => in_array($value, ['tool', 'provider', 'turn'], true),
                'mida.tool' => MidaToolRegistry::isKnownTool($value),
                'mida.provider' => in_array($value, ['azure', 'fireworks'], true),
                'mida.stage' => in_array($value, ['turn', 'send', 'persist', 'stream', 'memory_recall', 'runtime', 'validation', 'unhandled'], true),
                'mida.exception' => class_exists($value, false) && is_a($value, Throwable::class, true),
                'mida.azure_status' => preg_match('/^[1-5][0-9]{2}$/', $value) === 1,
                'mida.azure_code' => preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $value) === 1,
                'mida.streaming' => in_array($value, ['true', 'false'], true),
                default => false,
            };
            if ($valid) {
                $safe->setTag($key, $value);
            }
        }

        $context = $event->getContexts()['mida'] ?? [];
        $technical = [];
        foreach (['user_id', 'conversation_id'] as $key) {
            if (isset($context[$key]) && is_int($context[$key]) && $context[$key] > 0) {
                $technical[$key] = $context[$key];
            }
        }
        if ($technical !== []) {
            $safe->setContext('mida', $technical);
        }

        return $safe;
    }

    /**
     * Leave a trail of the tool calls that preceded a failure. GlitchTip shows
     * these on the event, which is what turns "get_process blew up" into "the
     * model called list_processes, then get_process with an id it invented".
     */
    public function toolBreadcrumb(#[\SensitiveParameter] string $tool, #[\SensitiveParameter] array $args, #[\SensitiveParameter] ?User $user = null, ?int $conversationId = null): void
    {
        $this->safely(function () use ($tool, $args, $user, $conversationId) {
            if (! function_exists('\Sentry\addBreadcrumb')) {
                return;
            }

            \Sentry\addBreadcrumb(new \Sentry\Breadcrumb(
                \Sentry\Breadcrumb::LEVEL_INFO,
                \Sentry\Breadcrumb::TYPE_DEFAULT,
                'mida.tool',
                'tool: '.$this->safeIdentifier($tool),
                array_filter([
                    'arg_keys' => $this->argKeys($args),
                    'user_id' => $user?->id,
                    'role' => $this->role($user),
                    'conversation_id' => $conversationId,
                ], fn ($v) => $v !== null && $v !== []),
            ));
        });
    }

    /** A tool threw. Report it with the call shape, never the call values. */
    public function captureToolFailure(#[\SensitiveParameter] Throwable $e, #[\SensitiveParameter] string $tool, #[\SensitiveParameter] array $args, #[\SensitiveParameter] ?User $user, ?int $conversationId): void
    {
        $this->capture($e, [
            'mida.kind' => 'tool',
            'mida.tool' => $this->safeIdentifier($tool),
            'mida.arg_keys' => implode(',', $this->argKeys($args)),
        ], $user, $conversationId, 'Mida tool failed');
    }

    /**
     * The Azure call failed. $status is the HTTP status when we have one (the
     * useful signal: 429 = throttled, 401 = key rotated, 404 = deployment gone).
     */
    public function captureProviderFailure(#[\SensitiveParameter] Throwable $e, #[\SensitiveParameter] string $provider, ?int $status, #[\SensitiveParameter] ?User $user, ?int $conversationId, bool $streaming = false, ?string $errorCode = null): void
    {
        $this->capture($e, array_filter([
            'mida.kind' => 'provider',
            'mida.provider' => $this->safeIdentifier($provider),
            'mida.azure_status' => $status !== null ? (string) $status : null,
            // LF-100895: «content_filter» vs «invalid_request» etc.; identifier-shaped only.
            'mida.azure_code' => $errorCode !== null && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $errorCode) === 1 ? $errorCode : null,
            'mida.streaming' => $streaming ? 'true' : 'false',
        ], fn ($v) => $v !== null), $user, $conversationId, 'Mida provider failed');
    }

    /** Anything else that broke a turn (persistence, deadline, memory writes). */
    public function captureTurnFailure(#[\SensitiveParameter] Throwable $e, #[\SensitiveParameter] ?User $user, ?int $conversationId, #[\SensitiveParameter] string $stage = 'turn'): void
    {
        $this->capture($e, [
            'mida.kind' => 'turn',
            'mida.stage' => $this->safeIdentifier($stage),
        ], $user, $conversationId, 'Mida turn failed');
    }

    // ------------------------------------------------------------ internals --

    private function capture(#[\SensitiveParameter] Throwable $e, array $tags, #[\SensitiveParameter] ?User $user, ?int $conversationId, string $logMessage): void
    {
        // The local log stays regardless of whether the SDK is present: it is the
        // fallback when GlitchTip is unreachable and the only trail in tests.
        Log::error($logMessage, array_merge($tags, [
            'error_class' => $e::class,
            'error_file' => $e->getFile(),
            'error_line' => $e->getLine(),
            'error_code' => is_numeric($e->getCode()) ? (int) $e->getCode() : null,
            'trace' => array_map(static fn ($frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'function'])), $e->getTrace()),
            'user_id' => $user?->id,
            'conversation_id' => $conversationId,
        ]));

        $tags['mida.exception'] = $e::class;

        $this->safely(function () use ($e, $tags, $user, $conversationId) {
            if (! function_exists('\Sentry\captureException') || ! function_exists('\Sentry\configureScope')) {
                return;
            }

            \Sentry\withScope(function (\Sentry\State\Scope $scope) use ($e, $tags, $user, $conversationId) {
                foreach ($tags as $key => $value) {
                    $scope->setTag($key, (string) $value);
                }

                $scope->setContext('mida', array_filter([
                    'user_id' => $user?->id,
                    'role' => $this->role($user),
                    'conversation_id' => $conversationId,
                ], fn ($v) => $v !== null));
                \Sentry\captureException($e);
            });
        });
    }

    /**
     * Argument KEYS only, sorted and capped. Values are client data by
     * definition (nome, NIF, capital, motivo de cancelamento) and never leave
     * the database.
     */
    private function argKeys(#[\SensitiveParameter] array $args): array
    {
        $keys = array_map(
            fn ($k) => $this->safeArgKey((string) $k),
            array_keys($args)
        );
        sort($keys);

        return array_slice($keys, 0, 25);
    }

    private function role(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        try {
            $role = $user->getRoleNames()->first();

            return $role === null ? null : $this->safeIdentifier($role);
        } catch (Throwable) {
            return null;
        }
    }

    private function safeIdentifier(#[\SensitiveParameter] string $value): string
    {
        $allowed = [
            'azure', 'tool', 'turn', 'send', 'stream', 'persist', 'memory_recall', 'runtime', 'validation', 'unhandled',
            'get_process', 'list_processes', 'list_leads', 'list_notifications',
        ];

        if (in_array($value, $allowed, true) || MidaToolRegistry::isKnownTool($value)) {
            return $value;
        }

        return '[redacted]';
    }

    private function safeArgKey(#[\SensitiveParameter] string $value): string
    {
        $allowed = ['nome', 'nif', 'capital', 'cancel_reason', 'dry_run', 'id', 'page', 'limit', 'query'];

        return in_array($value, $allowed, true) ? $value : '[redacted]';
    }

    /** A reporting failure is never allowed to break the reply. */
    private function safely(#[\SensitiveParameter] callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable) {
            // Deliberately silent: we are already on an error path.
        }
    }
}
