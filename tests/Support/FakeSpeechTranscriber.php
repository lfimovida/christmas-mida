<?php

namespace Tests\Support;

use App\Services\Speech\SpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use App\Services\Speech\TranscriptionResult;

/**
 * LF-1465 — o serviço de voz falso: devolve o texto combinado ou lança o erro
 * combinado, e conta as chamadas (a prova de que o 2.º clique e a chegada de
 * uma mensagem NÃO chamam o Azure).
 */
class FakeSpeechTranscriber implements SpeechTranscriber
{
    public int $calls = 0;

    /** @var list<string> */
    public array $paths = [];

    public bool $isConfigured = true;

    public function __construct(
        public string $text = 'Bom dia, segue o recibo de vencimento em anexo.',
        public ?SpeechTranscriptionException $failure = null,
        /** Corre a meio da chamada (para simular um 2.º clique ou uma retirada). */
        public ?\Closure $during = null,
    ) {}

    public function configured(): bool
    {
        return $this->isConfigured;
    }

    public function transcribe(string $path, string $mime, ?string $expectedSha256 = null): TranscriptionResult
    {
        $this->calls++;
        $this->paths[] = $path;

        if ($this->during) {
            ($this->during)();
        }
        if ($this->failure) {
            throw $this->failure;
        }

        return new TranscriptionResult($this->text, 'fast', 200, (int) @filesize($path), 4.2, 321);
    }
}
