<?php

namespace App\Services\Mida\Contracts;

use Closure;

/**
 * LF-100059 — a real, HTTP-backed provider built from config (Azure OpenAI,
 * Fireworks, or a fallback chain of them), as opposed to the in-memory fakes
 * the tests bind to MidaProvider.
 *
 * Callers use it for two things: a turn deadline (MidaChatService) and the
 * model identifier recorded next to an answer (email summaries, ticket
 * drafts). Kept apart from MidaProvider for the same reason as
 * MidaStreamingProvider: the fakes must not grow methods they never call.
 */
interface MidaConfiguredProvider extends MidaStreamingProvider
{
    /** A copy bound to one Mida turn; the shared instance stays turn-free. */
    public function withTurnBudget(float $deadline, Closure $assertActive): self;

    /** Azure deployment or Fireworks model id that answered (or will answer). */
    public function model(): string;
}
