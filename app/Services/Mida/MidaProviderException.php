<?php

namespace App\Services\Mida;

use RuntimeException;

/**
 * Thrown when the AI provider answers with a non-2xx.
 *
 * A RuntimeException, so every existing `catch (RuntimeException)` keeps
 * treating it as an expected, user-facing failure with a PT-PT message. The
 * HTTP status rides along so MidaErrorReporter can tag the GlitchTip event with
 * it — 429 (throttled), 401 (key rotated) and 404 (deployment renamed) are three
 * completely different incidents behind the same apology to the user.
 */
class MidaProviderException extends RuntimeException
{
    /** @param ?string $errorCode the provider's machine code (LF-100895), never its message */
    public function __construct(#[\SensitiveParameter] string $message, public readonly ?int $status = null, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    public const CONTENT_FILTERED_PUBLIC = 'Não posso responder a esse pedido tal como está escrito. Reformule a pergunta e tente de novo.';

    public static function publicMessage(?int $status): string
    {
        return match (true) {
            $status === 429 => 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.',
            $status !== null && $status >= 500 => 'O serviço de IA está temporariamente indisponível. Tente novamente dentro de instantes.',
            default => 'Não foi possível concluir o pedido da Mida. Tente novamente.',
        };
    }

    /** Only fixed, application-owned operational messages can reach the user. */
    public static function publicFailure(\Throwable $exception): string
    {
        return match ($exception->getMessage()) {
            'O pedido demorou demasiado tempo. Tente uma pergunta mais simples.' => 'O pedido demorou demasiado tempo. Tente uma pergunta mais simples.',
            AzureOpenAIProvider::UNREACHABLE_MESSAGE => AzureOpenAIProvider::UNREACHABLE_MESSAGE,
            'Mida lifecycle lock unavailable.' => 'A Mida está a atualizar o contexto. Tente novamente dentro de instantes.',
            'A conversa já não está disponível.' => 'A conversa já não está disponível.',
            'O contexto da Mida deixou de estar disponível.' => 'O contexto da Mida deixou de estar disponível.',
            MidaWriteGate::STALE_PUBLIC => MidaWriteGate::STALE_PUBLIC,
            // LF-100883 — both mean «repeating the same thing fails again»; the
            // generic «Tente novamente» sent people into a loop.
            AzureOpenAIProvider::CONTEXT_EXCEEDED_MESSAGE => AzureOpenAIProvider::CONTEXT_EXCEEDED_MESSAGE,
            AzureOpenAIProvider::CONTENT_FILTERED_MESSAGE => self::CONTENT_FILTERED_PUBLIC,
            default => self::publicMessage($exception instanceof self ? $exception->status : null),
        };
    }
}
