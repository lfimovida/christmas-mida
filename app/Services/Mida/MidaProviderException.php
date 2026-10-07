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
    public function __construct(#[\SensitiveParameter] string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    public static function publicMessage(?int $status): string
    {
        return $status === 429
            ? 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.'
            : 'Não foi possível concluir o pedido da Mida. Tente novamente.';
    }
}
