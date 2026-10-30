<?php

namespace Tests\Fixtures;

use App\Services\Mida\Contracts\MidaProvider;

/** Extractive, deterministic model for synthetic browser validation; never uses a transport. */
class EmailSummarySyntheticProvider implements MidaProvider
{
    public function name(): string
    {
        return 'browser-validation-synthetic-v3';
    }

    public function chat(array $messages, array $tools = []): array
    {
        $emails = json_decode((string) ($messages[1]['content'] ?? '[]'), true, flags: JSON_THROW_ON_ERROR);
        $count = count($emails);
        $text = $count === 1 ? 'Resumo sintético local de um email.' : "Resumo sintético local de {$count} emails analisados.";
        foreach ($emails as $index => $email) {
            $subject = $this->excerpt((string) ($email['subject'] ?? ''), $count === 1 ? 160 : 16);
            $body = $this->excerpt((string) ($email['body'] ?? ''), $count === 1 ? 1600 : 36);
            $label = $count === 1 ? 'Email' : 'Email '.($index + 1);
            $text .= "\n{$label}".($subject !== '' ? " «{$subject}»" : '').': ';
            $text .= $body !== '' ? "«{$body}»" : 'não há conteúdo suficiente para um resumo mais detalhado.';
        }

        return ['content' => $text, 'tool_calls' => [], 'finish_reason' => 'stop'];
    }

    private function excerpt(string $text, int $limit): string
    {
        $text = preg_replace('/\[(?:titular|NIF|email|IBAN|telefone)\]/iu', '', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        // Keep model-output restrictions: quote local facts without emitting external links.
        $text = preg_replace('~(?:https?|ftp|mailto|javascript|data):\S*|www\.\S*~iu', '[ligação omitida]', $text);

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text;
    }
}
