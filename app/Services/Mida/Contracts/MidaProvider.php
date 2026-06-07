<?php

namespace App\Services\Mida\Contracts;

interface MidaProvider
{
    /**
     * Run a single chat completion turn.
     *
     * @param array $messages OpenAI-shaped messages (role/content/tool_calls/tool_call_id).
     * @param array $tools    OpenAI tool definitions (may be empty).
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
    public function chat(array $messages, array $tools = []): array;

    public function name(): string;
}
