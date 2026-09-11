<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\Log;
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
     * Leave a trail of the tool calls that preceded a failure. GlitchTip shows
     * these on the event, which is what turns "get_process blew up" into "the
     * model called list_processes, then get_process with an id it invented".
     */
    public function toolBreadcrumb(string $tool, array $args, ?User $user = null, ?int $conversationId = null): void
    {
        $this->safely(function () use ($tool, $args, $user, $conversationId) {
            if (! function_exists('\Sentry\addBreadcrumb')) {
                return;
            }

            \Sentry\addBreadcrumb(new \Sentry\Breadcrumb(
                \Sentry\Breadcrumb::LEVEL_INFO,
                \Sentry\Breadcrumb::TYPE_DEFAULT,
                'mida.tool',
                "tool: {$tool}",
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
    public function captureToolFailure(Throwable $e, string $tool, array $args, ?User $user, ?int $conversationId): void
    {
        $this->capture($e, [
            'mida.kind' => 'tool',
            'mida.tool' => $tool,
            'mida.arg_keys' => implode(',', $this->argKeys($args)),
        ], $user, $conversationId, "Mida tool {$tool} failed");
    }

    /**
     * The Azure call failed. $status is the HTTP status when we have one (the
     * useful signal: 429 = throttled, 401 = key rotated, 404 = deployment gone).
     */
    public function captureProviderFailure(Throwable $e, string $provider, ?int $status, ?User $user, ?int $conversationId, bool $streaming = false): void
    {
        $this->capture($e, array_filter([
            'mida.kind' => 'provider',
            'mida.provider' => $provider,
            'mida.azure_status' => $status !== null ? (string) $status : null,
            'mida.streaming' => $streaming ? 'true' : 'false',
        ], fn ($v) => $v !== null), $user, $conversationId, "Mida provider {$provider} failed");
    }

    /** Anything else that broke a turn (persistence, deadline, memory writes). */
    public function captureTurnFailure(Throwable $e, ?User $user, ?int $conversationId, string $stage = 'turn'): void
    {
        $this->capture($e, [
            'mida.kind' => 'turn',
            'mida.stage' => $stage,
        ], $user, $conversationId, 'Mida turn failed');
    }

    // ------------------------------------------------------------ internals --

    private function capture(Throwable $e, array $tags, ?User $user, ?int $conversationId, string $logMessage): void
    {
        // The local log stays regardless of whether the SDK is present: it is the
        // fallback when GlitchTip is unreachable and the only trail in tests.
        Log::error($logMessage, array_merge($tags, [
            'error' => $e->getMessage(),
            'user_id' => $user?->id,
            'conversation_id' => $conversationId,
        ]));

        $this->safely(function () use ($e, $tags, $user, $conversationId) {
            if (! function_exists('\Sentry\captureException') || ! function_exists('\Sentry\configureScope')) {
                return;
            }

            \Sentry\configureScope(function (\Sentry\State\Scope $scope) use ($tags, $user, $conversationId) {
                foreach ($tags as $key => $value) {
                    $scope->setTag($key, (string) $value);
                }

                $scope->setContext('mida', array_filter([
                    'user_id' => $user?->id,
                    'role' => $this->role($user),
                    'conversation_id' => $conversationId,
                ], fn ($v) => $v !== null));
            });

            \Sentry\captureException($e);
        });
    }

    /**
     * Argument KEYS only, sorted and capped. Values are client data by
     * definition (nome, NIF, capital, motivo de cancelamento) and never leave
     * the database.
     */
    private function argKeys(array $args): array
    {
        $keys = array_map(
            fn ($k) => mb_substr((string) $k, 0, 40),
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
            return $user->getRoleNames()->first();
        } catch (Throwable) {
            return null;
        }
    }

    /** A reporting failure is never allowed to break the reply. */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable) {
            // Deliberately silent: we are already on an error path.
        }
    }
}
