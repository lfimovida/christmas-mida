<?php

namespace App\Services\Speech;

/**
 * LF-1465 — o serviço que passa uma nota de voz a texto. Uma interface para os
 * testes trocarem o Azure por um falso (nenhum teste fala com a Microsoft) e
 * para um segundo fornecedor, se um dia houver, não tocar no resto.
 */
interface SpeechTranscriber
{
    /** Há credenciais? Sem elas o botão «Transcrever» nem se desenha. */
    public function configured(): bool;

    /**
     * Transcreve o ficheiro de áudio.
     *
     * @throws SpeechTranscriptionException com uma frase pt-PT para mostrar
     */
    public function transcribe(#[\SensitiveParameter] string $path, #[\SensitiveParameter] string $mime, #[\SensitiveParameter] ?string $expectedSha256 = null): TranscriptionResult;
}
