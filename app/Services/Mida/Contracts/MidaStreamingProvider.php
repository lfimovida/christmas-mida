<?php

namespace App\Services\Mida\Contracts;

/**
 * A MidaProvider that can also stream a turn as it is generated.
 *
 * Kept SEPARATE from MidaProvider on purpose. MidaProvider has implementations
 * all over the FINE extraction code and its tests, none of which stream anything
 * — folding chatStream() into it would force every one of them to grow a method
 * they never call. MidaChatService checks for this interface and falls back to
 * the plain chat() call (emitting the whole reply as a single delta) when the
 * bound provider does not implement it, so streaming degrades rather than breaks.
 */
interface MidaStreamingProvider extends MidaProvider
{
    /**
     * The same turn as chat(), streamed: $onDelta(string $text) is called with
     * each fragment of assistant text as it arrives, and the RETURN value is the
     * fully assembled turn in exactly the shape chat() returns — including
     * tool_calls, which the provider must reassemble from the fragments the wire
     * delivers (they arrive split across chunks, keyed by index).
     *
     * @param callable(string): void $onDelta
     *
     * @return array{
     *     content: ?string,
     *     tool_calls: array<int, array{id: string, name: string, arguments: string}>,
     *     finish_reason: string,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     total_tokens: int
     * }
     */
    public function chatStream(array $messages, array $tools, callable $onDelta): array;
}
